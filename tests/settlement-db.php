<?php
/** Disposable DB only. Run after mysql-case.php, never as part of web code.
 * The coordinator never opens PDO. Every worker connects after fork, so killed
 * workers lose their entire connection and cannot roll back via PHP shutdown.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || __DIR__ !== getcwd() || !is_file('config.php')
    || !is_file('mysql-case.php')) exit(101);
date_default_timezone_set('Asia/Tehran');
error_reporting(E_ALL);
set_error_handler(static function ($n,$text,$file,$line) {
    if (error_reporting() & $n) throw new RuntimeException('unexpected PHP warning '.basename($file).':'.$line);
    return false;
});
function verifyCase($value, string $test) {
    if (!$value) throw new UnexpectedValueException($test);
}
function terminateWorker(): never {
    posix_kill(getmypid(), SIGKILL);
    exit(102);
}

/** Test-only SQL hooks. No instrumentation is needed in the release. */
final class FaultStatement extends PDOStatement {
    protected function __construct() {}
    public function execute(?array $params=null): bool {
        global $pdo,$fault;
        $credit = preg_match('/^\s*UPDATE\s+\x60?user\x60?\s+SET\s+Balance\s*=\s*Balance\s*\+/i', $this->queryString);
        if ($credit && $fault === 'before-credit') {
            verifyCase($pdo->inTransaction(), 'credit without transaction');
            terminateWorker();
        }
        $result = parent::execute($params);
        if ($credit && $fault === 'after-credit') {
            verifyCase($pdo->inTransaction() && $this->rowCount()===1, 'credit not applied');
            terminateWorker();
        }
        return $result;
    }
}
final class FaultPDO extends PDO {
    public function commit(): bool {
        global $fault;
        if ($fault === 'before-commit') terminateWorker();
        $result=parent::commit();
        if ($fault === 'after-commit' && $result) terminateWorker();
        return $result;
    }
}
function sqlRun(string $s, ...$args): PDOStatement {
    global $pdo;
    $q=$pdo->prepare($s);
    $q->execute($args);
    return $q;
}
function cell(string $s, ...$args) {return sqlRun($s,...$args)->fetchColumn();}
function bootWorker(): void {
    global $pdo;
    require 'function.php';
    ini_set('error_log','test-review.log');
    require_once 'db/receipts.php';
    if (is_file('db/recovery.php')) require_once 'db/recovery.php';
    verifyCase($APIKEY==='offline' && preg_match('/^mysql:unix_socket=\//D',$dsn)
        && preg_match('/^mirza_test_recovery_[a-zA-Z0-9_]+$/D',$dbname)
        && $pdo->query('SELECT DATABASE()')->fetchColumn()===$dbname,'unsafe DB scope');
    $pdo = new FaultPDO($dsn,$usernamedb,$passworddb,$options);
    $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=6');
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FaultStatement::class]);
}
function worker(callable $work): int {
    $pid=pcntl_fork();
    verifyCase($pid>=0,'fork');
    if ($pid===0) {
        try {
            bootWorker();
            $work();
            verifyCase(!$GLOBALS['pdo']->inTransaction(),'leaked transaction');
            exit(0);
        } catch(Throwable $e) {
            $info = $e instanceof UnexpectedValueException || get_class($e)==='RuntimeException' && str_starts_with($e->getMessage(),'unexpected PHP warning') ? $e->getMessage() : get_class($e);
            if ($e instanceof PDOException) $info.=' SQLSTATE '.$e->getCode().' errno '.($e->errorInfo[1]??0);
            fwrite(STDERR,"FAIL ".$GLOBALS['stage'].' '.$info.' '.basename($e->getFile()).':'.$e->getLine()."\n");
            exit(103);
        }
    }
    return $pid;
}
function waitWorker(int $pid,bool $killed=false): bool {
    verifyCase(pcntl_waitpid($pid,$s)===$pid,'wait failed');
    return $killed ? pcntl_wifsignaled($s) && pcntl_wtermsig($s)===SIGKILL
                   : pcntl_wifexited($s) && pcntl_wexitstatus($s)===0;
}
function runCase(callable $work, bool $kill=false): void {
    verifyCase(waitWorker(worker($work),$kill),$kill?'expected SIGKILL':'worker failed');
}
function race(callable $work): void {
    $jobs=[];
    for ($i=0;$i<2;$i++) {
        [$leader,$peer]=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,0);
        stream_set_timeout($leader,8);
        stream_set_timeout($peer,8);
        $pid=worker(static function() use ($work,$peer,$leader,$i) {
            fclose($leader);
            $go=static function()use($peer) {
                verifyCase(fwrite($peer,'r')===1 && fread($peer,1)==='g','barrier');
            };
            $work($i,$go);
        });
        fclose($peer);
        $jobs[]=[$pid,$leader];
    }
    $ok=true;
    foreach($jobs as [$pid,$leader]) $ok=(fread($leader,1)==='r') && $ok;
    foreach($jobs as [$pid,$leader]) {if ($ok) fwrite($leader,'g');fclose($leader);}
    foreach($jobs as [$pid,$leader]) $ok=waitWorker($pid) && $ok;
    verifyCase($ok,'race failed');
}

function fixture(string $kind='zarinpal',string $target='topup',bool $wallet=false):array {
    global $owner;
    $id=bin2hex(random_bytes(5));
    $method=$kind;
    $state=$kind==='cart to cart'?'waiting':'Unpaid';
    $charge='charge-'.$id;
    $name='test_'.$id;
    $reference=$kind==='Star Telegram'?'{"stars":5}':'sample-'.$id;
    $invoice='f'.$id;
    $event=['currency'=>'XTR','total_amount'=>5,'telegram_payment_charge_id'=>$charge,'invoice_payload'=>$id];
    return compact('id','name','owner','method','state','reference','charge','event','target','wallet','invoice');
}
function insertFixture(array $f):void {
    extract($f,EXTR_SKIP);
    $now=date('Y/m/d H:i:s');
    sqlRun("UPDATE user SET Balance=500 WHERE id=?",$owner);
    if (!$wallet) {
        sqlRun("INSERT INTO payment_report (id_user,id_order,time,at_updated,price,payment_Status,Payment_Method,dec_not_confirmed,id_invoice)
            VALUES (?,?,?,?,?,?,?,?,'none')",$owner,$id,$now,$now,$target==='topup'?100:60,$state,$method,$reference);
    }
    if ($target==='topup') return;
    $toPay=$wallet?null:60;
    $orderKey=$wallet?null:$id;
    $status=$wallet?'processing':'unpaid';
    $buy=$target==='buy';
    sqlRun("INSERT INTO invoice (id_invoice,id_user,username,Status,id_payment,time_sell,notifctions,price_product,payable_amount)
          VALUES (?,?,?,?,?,?,'{\"volume\":false}',100,?)",$invoice,$owner,$name,$buy?$status:'active',$buy?$orderKey:null,time(),$buy?$toPay:null);
    if (!$buy) {
        $params=json_encode(['id_invoice'=>$invoice,'id_order'=>$id,'volume_value'=>17,'day'=>10,'volumebuy'=>3,'Service_time'=>30]);
        sqlRun("INSERT INTO service_other (id_user,username,value,type,time,price,status,output,payable_amount,id_payment)
            VALUES (?,?,?,?,?,100,?,'',?,?)",$owner,$name,$params,$target,$now,$status,$toPay,$orderKey);
    }
    if ($wallet) verifyCase(deductBalance(['agent'=>'f','id'=>$owner],100),'wallet debit');
}
function payment(array $f):array {
    return sqlRun('SELECT * FROM payment_report WHERE id_order=?',$f['id'])->fetch(PDO::FETCH_ASSOC);
}
function balance(array $f):int {
    return (int)cell('SELECT Balance FROM user WHERE id=?',$f['owner']);
}
function approval(array $f,bool $manual=true): Closure {
    extract($f,EXTR_SKIP);
    $row=payment($f);
    return match ($method) {
        'zarinpal'=>static fn()=>claimPaymentPaid($id,$method,$owner,verified:$row),
        'Star Telegram'=>static fn()=>(bool)checkoutStars($event,$owner,true),
        'cart to cart'=>static fn()=>ReceiptReview::claim($row,$manual?'reviewed':'auto',$manual)
    };
}
function verifyTopup(array $f,bool $paid):void {
    $p=payment($f);
    verifyCase($p['payment_Status']===($paid?'paid':$f['state']),'payment status');
    verifyCase(balance($f)===($paid?610:500),'balance incl. 10% reward');
    if ($f['method']==='Star Telegram') {
        $key=hash('sha256',$f['charge']);
        $ref=cell("SELECT value FROM config WHERE scope='settlement' AND name=?",$key);
        verifyCase($ref===($paid?$f['id']:false),'Stars idempotency key');
        if($paid) verifyCase(json_decode($p['dec_not_confirmed'],true)['charge']===$key,'Stars charge history');
    }
    if ($f['method']==='cart to cart' && $paid) {
        verifyCase(in_array($p['dec_not_confirmed'],[$f['reference']."\nreviewed",$f['reference']."\nauto"],true),'receipt history');
    }
    if (!$paid) verifyCase($p['dec_not_confirmed']===$f['reference'],'unchanged history');
}
function verifyTarget(array $f,string $state,int $amount): void {
    extract($f,EXTR_SKIP);
    $invoiceState=cell('SELECT Status FROM invoice WHERE id_invoice=?',$invoice);
    if ($target==='buy') {
        verifyCase($invoiceState===$state,'invoice state');
    } else {
        verifyCase($invoiceState==='active','original invoice preserved');
        verifyCase(cell('SELECT status FROM service_other WHERE username=? AND type=?',$name,$target)===$state,'service state');
    }
    verifyCase(balance($f)===$amount,'order balance');
}
function runSuite(bool $baseline): void {
    global $stage,$owner;
    $owner='99'.random_int(100000000,999999999);
    $stage='setup';
    runCase(static function()use($owner) {
        verifyCase(!cell("SELECT COUNT(*) FROM payment_report WHERE payment_Status IN ('processing','fulfilling')"),'unexpected pre-existing active payments');
        verifyCase(!cell("SELECT COUNT(*) FROM invoice WHERE Status='processing'"),'unexpected pre-existing active invoices');
        verifyCase(!cell("SELECT COUNT(*) FROM service_other WHERE status='processing'"),'unexpected pre-existing active services');
        sqlRun("INSERT INTO user (id,limit_usertest,roll_Status,username,Processing_value,Processing_value_one,Processing_value_tow,Processing_value_four,
            step,number,Balance,User_Status,pagenumber,message_count,last_message_time,agent,affiliatescount,affiliates,namecustom,number_username,
            register,verify,cardpayment) VALUES (?,0,0,'fixture','','','','','home','0',500,'Active',1,0,0,'f',0,0,'test','100','none',1,1)",$owner);
        foreach (['chashbackzarinpal','chashbackcart','chashbackstar'] as $name) config_set('pay',$name,'10');
    });
    foreach (['zarinpal','Star Telegram','cart to cart'] as $method) {
        foreach ($baseline?['after-commit']:['before-credit','after-credit','before-commit','after-commit'] as $point) {
            $stage=$method.' '.$point;
            $f=fixture($method);
            runCase(static fn()=>insertFixture($f));
            runCase(static function()use($f,$point) {
                $action=approval($f);
                $GLOBALS['fault']=$point;
                $action();
            },true);
            runCase(static function()use($f,$point,$baseline) {
                if ($baseline) {
                    verifyCase(!approval($f)() && payment($f)['payment_Status']==='processing' && balance($f)===500,'baseline gap');
                    return;
                }
                $settled=$point==='after-commit';
                verifyTopup($f,$settled);
                verifyCase(approval($f)()===!$settled,'retry result');
                verifyTopup($f,true);
                verifyCase(!approval($f,false)(),'late duplicate');
                verifyTopup($f,true);
            });
            if (!$baseline) runCase(static function()use($f) {
                verifyCase(!approval($f)() && !mirzaBeginDelivery($f['id']),'fresh process duplicate');
                verifyTopup($f,true);
            });
        }
        if ($baseline) continue;
        foreach ($method==='cart to cart'?[true,false]:[true] as $manual) {
            $stage=$method.' race '.(int)$manual;
            $f=fixture($method);
            runCase(static fn()=>insertFixture($f));
            race(static function($i,$go)use($f,$manual) {
                $act=approval($f,$i===0||$manual);
                $go();
                $act();
            });
            runCase(static function()use($f) {
                verifyTopup($f,true);
                verifyCase(!approval($f)(),'repeat race');
                verifyTopup($f,true);
            });
        }
    }
    if (!$baseline) {
        $stage='negative controls';
        runCase(static function() {
            $f=fixture(); insertFixture($f); $p=payment($f);
            $alt=$p; $alt['price']='101';
            verifyCase(!claimPaymentPaid($f['id'],'zarinpal',$f['owner'],verified:$alt),'changed quote');
            verifyCase(!claimPaymentPaid($f['id'],'plisio',$f['owner']),'method');
            verifyCase(!claimPaymentPaid($f['id'],'zarinpal','1'),'owner');
            verifyTopup($f,false);
            verifyCase(expirePendingPayment($f['id'],$f['owner'],'zarinpal') && !approval($f)(),'expired');
            verifyCase(balance($f)===500,'expired credit');
            $f=fixture('Star Telegram');insertFixture($f);
            verifyCase(!checkoutStars($f['event'],'1',true),'Stars owner');
            verifyCase(!checkoutStars(['total_amount'=>4]+$f['event'],$f['owner'],true),'Stars price');
            verifyCase(!checkoutStars(['currency'=>'USD']+$f['event'],$f['owner'],true),'Stars currency');
            verifyTopup($f,false);
            verifyCase(approval($f)(),'Stars first');
            $g=fixture('Star Telegram');insertFixture($g);
            verifyCase(!checkoutStars(['telegram_payment_charge_id'=>$f['charge']]+$g['event'],$g['owner'],true),'duplicate charge');
            verifyTopup($g,false);
        });
    }
    $all=$baseline?['buy']:['buy','extend_user','extra_user','extra_time_user'];
    foreach ($all as $kind) {
        foreach ($baseline?['pre-panel']:['post-claim','pre-panel','post-panel','before-commit','after-commit'] as $point) {
            $stage=$kind.' '.$point;
            $f=fixture('zarinpal',$kind);
            $marker='mock-panel-'.$f['id'];
            runCase(static fn()=>insertFixture($f));
            runCase(static function()use($f,$point,$marker) {
                verifyCase(approval($f)(),'linked claim');
                if ($point==='post-claim') terminateWorker();
                $ctx=mirzaBeginDelivery($f['id']);
                verifyCase(($ctx['type']??null)===$f['target'],'wrong delivery type');
                if ($point==='pre-panel') terminateWorker();
                mirzaDeliver($ctx,static function()use($f,$marker,$point) {
                    verifyCase(!$GLOBALS['pdo']->inTransaction(),'network inside transaction');
                    file_put_contents($marker,'1',FILE_APPEND|LOCK_EX);
                    if ($point==='post-panel') terminateWorker();
                    $GLOBALS['fault']=$point;
                    return ['status'=>true,'username'=>$f['name']];
                });
            },true);
            $early=$point==='post-claim';
            $success=$point==='after-commit';
            $expected=$early?500:($success?466:460);
            $complete=$kind==='buy'?'active':'paid';
            runCase(static function()use($f,$early,$success,$expected,$complete,$baseline) {
                verifyCase(!approval($f)(),'duplicate service claim');
                if (!$early) verifyCase(!mirzaBeginDelivery($f['id']),'duplicate reservation');
                verifyCase(payment($f)['payment_Status']===($success?'paid':($early?'processing':'fulfilling')),'reservation status');
                verifyTarget($f,$success?$complete:($early?'unpaid':'processing'),$expected);
                if (!$baseline) verifyCase(mirzaReviewStalledDeliveries(time())===0,'young order changed');
            });
            if ($baseline) continue;
            if (!$success) race(static function($i,$go) {
                $go();
                mirzaReviewStalledDeliveries(time()+1900);
            });
            runCase(static function()use($f,$success,$expected,$complete,$marker,$point) {
                verifyCase(mirzaReviewStalledDeliveries(time()+1900)===0,'sweep replay');
                verifyCase(payment($f)['payment_Status']===($success?'paid':'review'),'sweep status');
                verifyCase(!approval($f)() && !mirzaBeginDelivery($f['id']),'late claim');
                verifyTarget($f,$success?$complete:'review',$expected);
                $calls=is_file($marker)?file_get_contents($marker):'';
                verifyCase($calls===(in_array($point,['pre-panel','post-claim'],true)?'':'1'),'external call count');
            });
        }
        if ($baseline) continue;
        $stage=$kind.' failure';
        runCase(static function()use($kind) {
            $f=fixture('zarinpal',$kind);
            insertFixture($f);
            verifyCase(approval($f)(),'linked claim');
            $ctx=mirzaBeginDelivery($f['id']);
            verifyCase($ctx && mirzaFinishDelivery($ctx,'failed'),'refund');
            verifyCase(!mirzaFinishDelivery($ctx,'failed') && !mirzaFinishDelivery($ctx,'success'),'double refund');
            verifyTarget($f,$kind==='buy'?'Unsuccessful':'failed',560);
        });
        $stage=$kind.' wallet processing';
        runCase(static function()use($kind) {
            $f=fixture('zarinpal',$kind,true);
            insertFixture($f);
            verifyCase(mirzaReviewStalledDeliveries(time())===0,'young wallet order');
            verifyTarget($f,'processing',400);
            verifyCase(mirzaReviewStalledDeliveries(time()+1900)===1,'stalled wallet order');
            verifyCase(mirzaReviewStalledDeliveries(time()+1900)===0,'duplicate wallet sweep');
            verifyTarget($f,'review',400);
        });
    }
}
$stage='init';
try {
    $baseline=($argv[1]??'')==='--baseline';
    runSuite($baseline);
    echo $baseline?'REPRODUCED topups=3 pending_delivery=1':'PASS topup_kills=12 approval_races=4 service_kills=20 recovery_races=16 refunds=4 wallet_reviews=4 negative_controls=ok';
} catch(Throwable $e) {
    fwrite(STDERR,'FAILED '.$stage."\n");
    exit(1);
}
