<?php
// Isolated MariaDB/MySQL copy only. No panel or Telegram modules loaded.
if (PHP_SAPI!=='cli' || __DIR__!==getcwd() || !is_file('mysql-case.php')) exit(101);
require 'config.php';
if ($APIKEY!=='offline' || !str_starts_with($dsn,'mysql:unix_socket=/') ||
    !preg_match('/^mirza_test_recovery_[A-Za-z0-9_]+$/D',$dbname) ||
    $pdo->query('SELECT DATABASE()')->fetchColumn()!==$dbname) exit(102);
require 'db/automatic_removal.php';
ini_set('error_log','test-removal.log');
date_default_timezone_set('Asia/Tehran');
function clearSelectCache($table) {}
function config_all($scope, $fresh) {return ['cron_status'=>'{"remove":true,"remove_volume":true}','removedayc'=>7,'cronvolumere'=>7];}
function demandRemoval($pass,$msg) {if (!$pass) throw new RuntimeException($msg);}
function execRemoval($q, ...$args) {
    global $pdo;
    $s=$pdo->prepare($q);$s->execute($args);return $s;
}
$other=new PDO($dsn,$usernamedb,$passworddb,$options);
$panel=execRemoval("SELECT id,name_panel,code_panel,type,status,url_panel FROM marzban_panel WHERE type='marzban' AND status='active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$buyer=execRemoval("SELECT id FROM user WHERE id REGEXP '^[1-9][0-9]*$' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
demandRemoval($buyer && $panel,'fixture missing');
foreach (['time','volume','unknown','recheck'] as $mode) {
    $id=bin2hex(random_bytes(6));$name='autocheck_'.$id;
    execRemoval("INSERT INTO invoice (id_invoice,id_user,username,Service_location,Status,notifctions)
        VALUES(?,?,?,?,'active','{}')",$id,$buyer['id'],$name,$panel['name_panel']);
    try {
        $row=execRemoval('SELECT * FROM invoice WHERE id_invoice=?',$id)->fetch(PDO::FETCH_ASSOC);
        $mock=new class {
            public $calls=0;
            public $locked=false;
            public function DataUser($location,$name) {
                global $mode;
                if ($this->calls) return ['status'=>'Unsuccessful','msg'=>$mode==='recheck'?'timeout':'User not found'];
                $isVolume=$mode==='volume';
                return ['status'=>$isVolume?'limited':'expired','username'=>$name,'expire'=>$isVolume?time()+600:time()-9*86400,
                    'online_at'=>date('c',time()-9*86400),'data_limit_reset'=>'no_reset','data_limit'=>5,'used_traffic'=>6];
            }
            public function RemoveUser($location,$name) {
                global $mode,$pdo,$other,$id;
                $this->calls++;
                $state=$other->prepare('SELECT Status FROM invoice WHERE id_invoice=?');$state->execute([$id]);
                $this->locked=(!$pdo->inTransaction() && $state->fetchColumn()==='review' &&
                    mirzaServiceMutation($other,$name,fn()=>false,true));
                if ($mode==='unknown') throw new RuntimeException('simulated timeout');
                return ['status'=>'successful','username'=>$name];
            }
        };
        $reason=$mode==='volume'?'removevolume':'removeTime';
        $run=fn()=>AutomaticRemoval::attempt($pdo,$mock,$row,$panel,$buyer,$reason);
        $denied=mirzaServiceMutation($other,$name,$run,null);
        demandRemoval($denied===false && !$mock->calls,'conflicting renewal');
        $ok=in_array($mode,['time','volume'],true);
        demandRemoval($run()===$ok && $mock->calls===1 && $mock->locked,'reservation '.$mode);
        demandRemoval(execRemoval('SELECT Status FROM invoice WHERE id_invoice=?',$id)->fetchColumn()===($ok?$reason:'review'),'wrong state '.$mode);
        demandRemoval(!$run() && $mock->calls===1,'duplicate');
        demandRemoval(mirzaServiceMutation($other,$name,fn()=>true,false),'leaked lock');
    } finally { execRemoval('DELETE FROM invoice WHERE id_invoice=? AND username=?',$id,$name); }
}
echo 'PASS';
