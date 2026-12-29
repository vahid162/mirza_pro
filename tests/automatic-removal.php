<?php
// Run the actual cron loop in memory. Never load the bot configuration or
// contact a panel. Only explicit confirmation plus absence may send a notice.
if (PHP_SAPI !== 'cli') exit(1);
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../db/automatic_removal.php';
$source = file_get_contents(__DIR__ . '/../cronbot/NoticationsService.php');
eval(substr($source, strpos($source, 'class ServiceMonitor'), strpos($source, '// Execute the volume monitoring') - strpos($source, 'class ServiceMonitor')));
set_error_handler(static function ($n,$text,$file,$line) {throw new ErrorException($text,0,$n,$file,$line);});
$log = tempnam(sys_get_temp_dir(), 'auto-remove-');
ini_set('error_log', $log);
$count = 0;
function expectRemoval(bool $ok, string $test) {
    ++$GLOBALS['count'];
    if (!$ok) throw new RuntimeException($test);
}
function clearSelectCache($table) {}
function select($table,$field,$key,$value,$mode='select') {
    global $pdo;
    $q=$pdo->prepare("SELECT * FROM $table WHERE $key=?"); $q->execute([$value]);
    return $q->fetch(PDO::FETCH_ASSOC);
}
function config_get(...$args) {return 1;}
function config_all(string $scope, bool $fresh=false) {return $GLOBALS['settings'];}
function languagechange($root) {return require dirname(__DIR__).'/lang/fa.php';}
function formatBytes($n) {return 'sample';}
function telegram(...$args) {$GLOBALS['reports']++;}
function sendmessage(...$args) {$GLOBALS['sent']++;}
class ManagePanel {
    function DataUser($location, $name) {
        global $account,$calls,$reads,$mode;
        ++$reads;
        if ($calls) {
            if ($mode==='still-present') return $account;
            return ['status'=>'Unsuccessful','msg'=>$mode==='read-failed'?'timeout':'User not found'];
        }
        if ($reads>1 && $mode==='renewed') return ['status'=>'active']+$account;
        if ($reads>1 && $mode==='turned-off') $GLOBALS['settings']['cron_status']='{}';
        return $account;
    }
    function RemoveUser($location, $name) {
        global $pdo,$calls,$mode;
        ++$calls;
        $GLOBALS['reserved']=!$pdo->inTransaction() && $pdo->query("SELECT Status FROM invoice WHERE id_invoice='abc'")->fetchColumn()==='review';
        if ($mode==='timeout') throw new RuntimeException('fixture timeout');
        if ($mode==='refused') return ['status'=>'Unsuccessful'];
        if ($mode==='invalid') return null;
        if ($mode==='ambiguous') return ['status'=>'successful','outcome_unknown'=>true];
        if ($mode==='mismatch') return ['status'=>'successful','username'=>'wrong'];
        if ($mode==='stale') $pdo->exec("UPDATE invoice SET Status='disablebyadmin'");
        return ['status'=>'successful','username'=>$name];
    }
}
function setupRemoval(string $test) {
    global $mode,$pdo,$settings,$account,$calls,$sent,$reports,$reads,$reserved;
    $mode=$test;$calls=$sent=$reports=$reads=0;$reserved=false;
    $pdo=new PDO('sqlite::memory:');
    $pdo->exec("CREATE TABLE user(id TEXT PRIMARY KEY,status_cron INTEGER);
        CREATE TABLE invoice(id_invoice TEXT PRIMARY KEY,id_user TEXT,username TEXT,Service_location TEXT,Status TEXT,
            name_product TEXT,bottype TEXT,time_cron INTEGER,notifctions TEXT);
        CREATE TABLE marzban_panel(id INTEGER PRIMARY KEY,name_panel TEXT,code_panel TEXT,status TEXT,type TEXT,url_panel TEXT,inboundstatus TEXT);
        CREATE TABLE service_other(id INTEGER PRIMARY KEY,username TEXT,status TEXT,output TEXT);
        INSERT INTO user VALUES ('1',1);
        INSERT INTO marzban_panel VALUES (1,'demo','p','active','marzban','https://panel.invalid','off');
        INSERT INTO invoice VALUES ('abc','1','sample','demo','active','regular',NULL,NULL,'{\"time\":false,\"volume\":false}')");
    $settings=['cron_status'=>'{"day":false,"volume":false,"remove":true,"remove_volume":true}',
        'removedayc'=>7,'cronvolumere'=>7,'Channel_Report'=>1];
    $account=['status'=>'limited','username'=>'sample','data_limit'=>5,'used_traffic'=>6,'data_limit_reset'=>'no_reset',
        'expire'=>time()+86400,'online_at'=>date('c',time()-8*86400)];
}
function removalState() {return $GLOBALS['pdo']->query("SELECT Status FROM invoice WHERE id_invoice='abc'")->fetchColumn();}
try {
    foreach (['time','volume','both','off','refused','timeout','mismatch','invalid','ambiguous','read-failed','still-present','stale'] as $test) {
        setupRemoval($test);
        if ($test==='both' || $test==='time') $account['expire']=time()-8*86400;
        if ($test==='time') $account['status']='expired';
        if ($test==='off') $pdo->exec("UPDATE user SET status_cron=0");
        (new ServiceMonitor())->RunNotifactions();
        $ok=in_array($test,['time','volume','both','off'],true);
        $target=$ok?($account['expire']<time()?'removeTime':'removevolume'):($test==='stale'?'disablebyadmin':'review');
        expectRemoval($calls===1 && $reserved && removalState()===$target,"durable $test");
        expectRemoval($sent===(int)($ok && $test!=='off') && $reports===(int)$ok,"notification $test");
        $pdo->exec('UPDATE invoice SET time_cron=NULL');
        (new ServiceMonitor())->RunNotifactions();
        expectRemoval($calls===1,"no retry $test");
    }
    foreach (['renewed','turned-off','transfer','duplicate','other-user','processing','review','pending','unpaid','disabled','agent','duplicate-panel'] as $test) {
        setupRemoval($test);
        if ($test==='transfer') $pdo->exec("INSERT INTO service_other VALUES(1,'sample','paid','source_cleanup_pending')");
        if (in_array($test,['processing','review','pending','unpaid'],true)) $pdo->exec("INSERT INTO service_other VALUES(1,'sample','$test','')");
        if ($test==='duplicate') $pdo->exec("INSERT INTO invoice VALUES ('dup','1','sample','demo','active','other',NULL,NULL,'{\"time\":false,\"volume\":false}')");
        if ($test==='other-user') $account['username']='different';
        if ($test==='disabled') $pdo->exec("UPDATE marzban_panel SET status='disabled'");
        if ($test==='agent') $pdo->exec("UPDATE invoice SET bottype='agent'");
        if ($test==='duplicate-panel') $pdo->exec("INSERT INTO marzban_panel VALUES (2,'demo','q','active','marzban','https://second.invalid','off')");
        (new ServiceMonitor())->RunNotifactions();
        expectRemoval(!$calls && !$sent && !$reports && removalState()==='active',"skip $test");
    }
    setupRemoval('invalid-input');
    $now=time(); $panel=['type'=>'marzban'];
    foreach (['online_at'=>['offline','last week','2026-02-31 13:15:00',null,date('c',$now-6*86400),date('c',$now+60)],
        'data_limit'=>[0,null,7], 'used_traffic'=>[1,null], 'status'=>['expired','Unknown','active','on_hold'],
        'data_limit_reset'=>['month',null], 'error'=>['timeout']] as $k=>$values) {
        foreach ($values as $v) expectRemoval(AutomaticRemoval::reason($settings,$panel,[$k=>$v]+$account,$now)===null,"bad $k");
    }
    foreach (['bad',-1,null] as $v) expectRemoval(AutomaticRemoval::reason(['cronvolumere'=>$v]+$settings,$panel,$account,$now)===null,'bad threshold');
    expectRemoval(AutomaticRemoval::reason($settings,['type'=>'x-ui_single'],$account,$now)==='removevolume','xui volume');
    expectRemoval(AutomaticRemoval::reason($settings,$panel,['expire'=>$now-7*86400]+$account,$now)==='removeTime','grace boundary');
    expectRemoval(AutomaticRemoval::reason(['cron_status'=>'{"remove":"false"}']+$settings,$panel,['expire'=>$now-8*86400]+$account,$now)===null,'bad policy');
    expectRemoval(!str_contains(file_get_contents($log),'sample'),'no raw username');
    echo "Automatic removal PASS ($count checks)\n";
} finally {unlink($log);}
