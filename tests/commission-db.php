<?php
// Destructive integration test ONLY in an ephemeral database. The harness
// copies this file to a disposable application root alongside config.php.
// No production paths, Telegram, web callbacks or provider calls are used.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || __DIR__ !== getcwd() || !is_file('config.php')
    || !is_file('mysql-case.php') || !is_file('db/commissions.php')) exit(101);
date_default_timezone_set('Asia/Tehran');
error_reporting(E_ALL);
set_error_handler(static function ($n,$text,$file,$line) {
    if (error_reporting() & $n) throw new RuntimeException('unexpected warning');
    return false;
});
function verifyCommissionDB($ok, string $test) {
    if (!$ok) throw new UnexpectedValueException($test);
}
function commissionStop(): never {
    posix_kill(getmypid(),SIGKILL);
    exit(102);
}
class CommissionStatement extends PDOStatement {
    protected function __construct() {}
    public function execute(?array $params=null): bool {
        $ok=parent::execute($params);
        if (($GLOBALS['fault'] ?? '')==='after-credit' && str_starts_with($this->queryString,'UPDATE user SET Balance = Balance +')) {
            verifyCommissionDB($GLOBALS['pdo']->inTransaction() && $this->rowCount()===1,'credit not atomic');
            commissionStop();
        }
        return $ok;
    }
}
class CommissionConnection extends PDO {
    public function commit(): bool {
        if (($GLOBALS['fault'] ?? '')==='before-commit') commissionStop();
        $ok=parent::commit();
        if (($GLOBALS['fault'] ?? '')==='after-commit' && $ok) commissionStop();
        return $ok;
    }
}
function commissionSql(string $query,...$args): PDOStatement {
    global $pdo;
    $q=$pdo->prepare($query);
    $q->execute($args);
    return $q;
}
function commissionScalar(string $query,...$args) {return commissionSql($query,...$args)->fetchColumn();}
function commissionWorker(callable $job): int {
    $pid=pcntl_fork();
    verifyCommissionDB($pid>=0,'fork');
    if ($pid===0) {
        try {
            global $pdo;
            require 'function.php';
            verifyCommissionDB($APIKEY==='offline' && str_starts_with($dsn,'mysql:unix_socket=/')
                && preg_match('/^mirza_test_recovery_[a-zA-Z0-9_]+$/D',$dbname)
                && $pdo->query('SELECT DATABASE()')->fetchColumn()===$dbname,'unsafe scope');
            $pdo=new CommissionConnection($dsn,$usernamedb,$passworddb,$options);
            $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
            $pdo->exec('SET SESSION innodb_lock_wait_timeout=6');
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[CommissionStatement::class]);
            $job();
            verifyCommissionDB(!$pdo->inTransaction(),'leaked transaction');
            exit(0);
        } catch(Throwable $e) {
            $name=$e instanceof UnexpectedValueException ? $e->getMessage() : get_class($e);
            if ($e instanceof PDOException) $name.=' errno '.($e->errorInfo[1]??0);
            fwrite(STDERR,"FAIL commission $name ".basename($e->getFile()).':'.$e->getLine()."\n");
            exit(103);
        }
    }
    return $pid;
}
function waitCommission(int $pid,bool $killed=false):bool {
    return pcntl_waitpid($pid,$s)===$pid && ($killed ? pcntl_wifsignaled($s) && pcntl_wtermsig($s)===SIGKILL
        : pcntl_wifexited($s) && pcntl_wexitstatus($s)===0);
}
function runCommission(callable $job,bool $kill=false):void {
    verifyCommissionDB(waitCommission(commissionWorker($job),$kill),'worker failed');
}
function commissionCreateUser(string $id,string $ref) {
    commissionSql("INSERT INTO user(id,limit_usertest,roll_Status,username,Processing_value,Processing_value_one,
        Processing_value_tow,Processing_value_four,step,number,Balance,User_Status,pagenumber,message_count,
        last_message_time,agent,affiliatescount,affiliates,namecustom,number_username,register,verify,cardpayment,score)
        VALUES (?,0,0,'fixture','','','','','home','0',500,'Active',1,0,0,'f',0,?,'test','100','none',1,1,0)", $id,$ref);
}
function commissionInvoice($id,$buyer,$ref,$route) {
    // The deployed schema links invoice.id_payment to payment_report.id_order.
    if ($route==='gateway') {
        commissionSql("INSERT INTO payment_report (id_user,id_order,time,at_updated,price,payment_Status,Payment_Method,id_invoice)
            VALUES (?,?,?,?,'60','fulfilling','zarinpal','none')",$buyer,$id,date('Y/m/d H:i:s'),date('Y/m/d H:i:s'));
    }
    commissionSql("INSERT INTO invoice (id_invoice,id_user,username,Status,id_payment,time_sell,notifctions,price_product,
        payable_amount,refral,name_product) VALUES (?,?,?,?,?,?,'{\"volume\":false}',110,?,?,'commission-fixture')",
        $id,$buyer,'name'.$id,$route==='miniapp'?'review':'processing',$route==='gateway'?$id:null,time(),$route==='gateway'?60:null,$ref);

}
function commissionActivate($id,$buyer,$route): bool {
    if ($route==='wallet') return finishWalletOrder('invoice',$id,$buyer,['status'=>true]);
    if ($route==='miniapp') return activateMiniInvoice($id,$buyer,'name'.$id);
    $ctx=['payment'=>commissionSql("SELECT * FROM payment_report WHERE id_order=?",$id)->fetch(),
        'invoice'=>commissionSql("SELECT * FROM invoice WHERE id_invoice=?",$id)->fetch(),
        'service'=>null,'original'=>null,'params'=>[],'price'=>110,'type'=>'buy'];
    return mirzaFinishDelivery($ctx,'success');
}
function checkCommissionBalance($ref,int $n) {
    verifyCommissionDB((int)commissionScalar('SELECT Balance FROM user WHERE id=?',$ref)===500+17*$n,'wallet amount');
    verifyCommissionDB((int)commissionScalar('SELECT score FROM user WHERE id=?',$ref)===2*$n,'score');
    verifyCommissionDB((int)commissionScalar("SELECT count(*) FROM referral_commissions WHERE referrer_id=?
        AND rate_percent=15 AND purchase_price=110 AND commission_amount=17 AND points=2",$ref)===$n,'ledger count');
}
try {
    $ref=(string)random_int(10000000000,19999999999);
    $buyer=(string)random_int(20000000000,29999999999);
    runCommission(static function () use ($ref,$buyer) {
        verifyCommissionDB(!commissionScalar('SELECT COUNT(*) FROM referral_commissions WHERE buyer_id=? OR referrer_id=?',
            $buyer,$ref),'fixture conflicts with existing commissions');
        commissionCreateUser($ref,'0');
        commissionCreateUser($buyer,$ref);
        commissionSql("UPDATE affiliates SET status_commission='oncommission',porsant_one_buy='off_buy_porsant'");
        commissionSql("UPDATE config SET value=15 WHERE scope='setting' AND name='affiliatespercentage'");
        commissionSql("UPDATE config SET value=1 WHERE scope='setting' AND name='scorestatus'");
    });
    $n=0;
    foreach (['wallet','miniapp','gateway'] as $route) {
        foreach (['after-credit','before-commit','after-commit'] as $point) {
            $id=bin2hex(random_bytes(6));
            runCommission(static fn()=>commissionInvoice($id,$buyer,$ref,$route));
            runCommission(static function () use ($id,$buyer,$route,$point) {
                $GLOBALS['fault']=$point;
                commissionActivate($id,$buyer,$route);
            },true);
            runCommission(static function () use ($id,$buyer,$ref,$route,$point,$n) {
                $committed=$point==='after-commit';
                checkCommissionBalance($ref,$n+(int)$committed);
                verifyCommissionDB((commissionScalar('SELECT Status FROM invoice WHERE id_invoice=?',$id)==='active')===$committed,'activation boundary');
                verifyCommissionDB(commissionActivate($id,$buyer,$route)===!$committed && !commissionActivate($id,$buyer,$route),'replay');
                checkCommissionBalance($ref,$n+1);
            });
            ++$n;
        }
    }
    foreach (['first','same'] as $case) {
        $owner=(string)random_int(30000000000,39999999999);
        $one=bin2hex(random_bytes(6));
        $two=$case==='same'?$one:bin2hex(random_bytes(6));
        runCommission(static function () use ($owner,$ref,$one,$two) {
            commissionSql("UPDATE affiliates SET porsant_one_buy='on_buy_porsant'");
            commissionCreateUser($owner,$ref);
            commissionInvoice($one,$owner,$ref,'wallet');
            if ($two!==$one) commissionInvoice($two,$owner,$ref,'miniapp');
        });
        $jobs=[];
        foreach ([[$one,'wallet'],[$two,$one===$two?'wallet':'miniapp']] as [$id,$route]) {
            [$leader,$peer]=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,0);
            stream_set_timeout($leader,8);
            stream_set_timeout($peer,8);
            $pid=commissionWorker(static function () use ($leader,$peer,$id,$owner,$route) {
                fclose($leader);
                verifyCommissionDB(fwrite($peer,'r')===1 && fread($peer,1)==='g','barrier');
                commissionActivate($id,$owner,$route);
            });
            fclose($peer);
            $jobs[]=[$pid,$leader];
        }
        foreach ($jobs as [$pid,$leader]) verifyCommissionDB(fread($leader,1)==='r','start');
        foreach ($jobs as [$pid,$leader]) fwrite($leader,'g');
        foreach ($jobs as [$pid,$leader]) {fclose($leader); verifyCommissionDB(waitCommission($pid),'race');}
        ++$n;
        runCommission(static function () use ($owner,$ref,$case,$n) {
            checkCommissionBalance($ref,$n);
            verifyCommissionDB((int)commissionScalar('SELECT COUNT(*) FROM referral_commissions WHERE first_buyer_id=?',$owner)===1,'first buyer');
            verifyCommissionDB((int)commissionScalar("SELECT COUNT(*) FROM invoice WHERE id_user=? AND Status='active'",$owner)===($case==='same'?1:2),'race invoices');
        });
    }
    echo 'PASS commission_kills=9 races=2 sources=3';
} catch(Throwable $e) {
    fwrite(STDERR,"FAIL commission integration\n");
    exit(1);
}
