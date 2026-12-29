<?php
// Synthetic SQL fixtures only. No configuration, live credentials or network.
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($n,$text,$file,$line) {throw new ErrorException($text,0,$n,$file,$line);});
require_once __DIR__ . '/../db/checkouts.php';
require_once __DIR__ . '/../db/settlement.php';
$source = file_get_contents(__DIR__ . '/../function.php');
$begin = strpos($source, 'function addBalance(');
eval(substr($source, $begin, strpos($source, 'require_once', $begin) - $begin));
$textbotlang = require __DIR__ . '/../lang/fa.php';
$checks = 0;
function verifyReferral($test, $name) {
    global $checks;
    ++$checks;
    if (!$test) throw new RuntimeException($name);
}
function clearSelectCache(...$args) {}
function config_get(...$args) {return 0;}
function sendmessage(...$args) {
    global $pdo, $messages;
    verifyReferral(!$pdo->inTransaction(), 'No message before local commit');
    ++$messages;
}
function telegram(...$args) {sendmessage(...$args);}
class LocalCommissionDB extends PDO {
    public function prepare(string $sql, array $opts=[]): PDOStatement|false {
        return parent::prepare(str_replace(' FOR UPDATE','',$sql), $opts);
    }
}
function commissionFixture($route): void {
    global $pdo, $messages;
    $messages = 0;
    $pdo = new LocalCommissionDB('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE user(id TEXT PRIMARY KEY, affiliates TEXT, Balance INTEGER, score INTEGER, bottype TEXT);
        INSERT INTO user VALUES ('1','2',100,0,NULL), ('2','0',50,1,NULL);
        CREATE TABLE affiliates(status_commission TEXT,porsant_one_buy TEXT);
        INSERT INTO affiliates VALUES ('oncommission','off_buy_porsant');
        CREATE TABLE config(scope TEXT,name TEXT,value TEXT);
        INSERT INTO config VALUES ('setting','scorestatus','1'),('setting','affiliatespercentage','15');
        CREATE TABLE admin(id_admin TEXT PRIMARY KEY);
        CREATE TABLE referral_commissions(invoice_id TEXT PRIMARY KEY,buyer_id TEXT,referrer_id TEXT,
            source TEXT,purchase_price REAL,rate_percent REAL,commission_amount INTEGER,points INTEGER,
            first_buyer_id TEXT UNIQUE,created_at INTEGER);
        CREATE TABLE invoice(id_invoice TEXT PRIMARY KEY,id_user TEXT,Status TEXT,username TEXT,
             price_product TEXT,refral TEXT,name_product TEXT,id_payment TEXT,bottype TEXT,payable_amount TEXT);
        INSERT INTO invoice VALUES ('inv','1','processing','client','110','2','plan',NULL,NULL,NULL);
        CREATE TABLE payment_report(id INTEGER PRIMARY KEY,id_order TEXT,id_user TEXT,price TEXT,
            payment_Status TEXT,Payment_Method TEXT,at_updated TEXT,bottype TEXT,id_invoice TEXT);
        CREATE TABLE service_other (id_payment TEXT)");
    if ($route === 'gateway') {
        $pdo->exec("INSERT INTO payment_report VALUES (1,'order','1','60','fulfilling','zarinpal',NULL,NULL,'none');
            UPDATE invoice SET id_payment='order',payable_amount='60'");
    } elseif ($route === 'miniapp') $pdo->exec("UPDATE invoice SET Status='review'");
}
function activateReferral($route, &$event) {
    global $pdo;
    if ($route === 'wallet') return finishWalletOrder('invoice','inv','1',['status'=>true],$event);
    if ($route === 'miniapp') return activateMiniInvoice('inv','1','client',$event);
    $ctx = ['payment'=>$pdo->query("SELECT * FROM payment_report")->fetch(PDO::FETCH_ASSOC),
        'invoice'=>$pdo->query("SELECT * FROM invoice")->fetch(PDO::FETCH_ASSOC),
        'service'=>null,'original'=>null,'params'=>[],'type'=>'buy','price'=>110];
    return mirzaFinishDelivery($ctx, 'success', $event);
}
function cellReferral($sql) {return $GLOBALS['pdo']->query($sql)->fetchColumn();}
foreach (['wallet','gateway','miniapp'] as $route) {
    commissionFixture($route);
    verifyReferral(activateReferral($route,$event) && !$pdo->inTransaction(), $route.' activated');
    verifyReferral($event['amount']===17 && $messages===0, $route.' postcommit without notification');
    verifyReferral(cellReferral("SELECT Balance FROM user WHERE id='2'")===67, $route.' rounded credit');
    verifyReferral(cellReferral("SELECT score FROM user WHERE id='2'")===3, $route.' score');
    verifyReferral(cellReferral("SELECT COUNT(*) FROM referral_commissions WHERE invoice_id='inv' AND referrer_id='2'
        AND buyer_id='1' AND purchase_price=110 AND commission_amount=17 AND points=2 AND source='$route' AND rate_percent=15")===1, 'ledger');
    mirzaNotifyReferral($event,['Channel_Report'=>1],null);
    verifyReferral($messages===3 && !activateReferral($route,$event), $route.' replay rejected');
    verifyReferral(cellReferral("SELECT Balance FROM user WHERE id='2'")===67 && $event===null, 'no replay credit or notice');

    foreach (['balance','score','ledger'] as $fault) {
        commissionFixture($route);
        $op = $fault==='ledger' ? 'INSERT ON referral_commissions' : "UPDATE OF $fault ON user";
        $pdo->exec("CREATE TRIGGER stop BEFORE $op BEGIN SELECT RAISE(FAIL,'blocked'); END");
        try {
            activateReferral($route,$event);
            throw new RuntimeException('missed fault');
        } catch (PDOException $e) {
            verifyReferral(str_contains($e->getMessage(),'blocked'), 'injected failure');
        }
        verifyReferral(!$pdo->inTransaction() && !cellReferral('SELECT COUNT(*) FROM referral_commissions')
            && cellReferral("SELECT Balance FROM user WHERE id='2'")===50 && cellReferral("SELECT score FROM user WHERE id='2'")===1
            && cellReferral("SELECT Status FROM invoice")===($route==='miniapp'?'review':'processing')
            && ($route!=='gateway' || cellReferral("SELECT payment_Status FROM payment_report")==='fulfilling'), $route.' atomic '.$fault);
        $pdo->exec('DROP TRIGGER stop');
        verifyReferral(activateReferral($route,$event) && $event['amount']===17, 'single recovery after rollback');
    }
    foreach (['processing','review','Unsuccessful','unpaid','active','end_of_time'] as $state) {
        commissionFixture($route);
        $pdo->exec("UPDATE affiliates SET porsant_one_buy='on_buy_porsant';
            INSERT INTO invoice(id_invoice,id_user,Status,name_product) VALUES ('old','1','$state','other')");
        $eligible = !in_array($state,['active','end_of_time'],true);
        verifyReferral(activateReferral($route,$event) && ($event!==null)===$eligible,'first-only '.$state);
        verifyReferral(cellReferral("SELECT COUNT(*) FROM referral_commissions WHERE first_buyer_id='1'")===(int)$eligible, 'first key');
    }
    foreach (["UPDATE affiliates SET status_commission='off'", "UPDATE invoice SET refral='1'",
        "UPDATE invoice SET refral='0'", "UPDATE invoice SET name_product='سرویس تست'"] as $change) {
        commissionFixture($route);
        $pdo->exec($change);
        verifyReferral(activateReferral($route,$event) && !$event && !cellReferral('SELECT COUNT(*) FROM referral_commissions'), 'ineligible referral');
    }
}
commissionFixture('wallet');
$pdo->beginTransaction();
verifyReferral(activateReferral('wallet',$event), 'outer activation');
mirzaNotifyReferral($event,[],null);
verifyReferral($pdo->inTransaction() && $messages===0, 'outer transaction preserved');
$pdo->rollBack();
verifyReferral(!cellReferral('SELECT COUNT(*) FROM referral_commissions') && cellReferral("SELECT Balance FROM user WHERE id='2'")===50, 'outer rollback');
// Check the production settings predicate, including its non-percent siblings.
$adminSource = file_get_contents(__DIR__ . '/../admin.php');
$begin = strpos($adminSource, 'if ($user[\'step\'] == "setbanner" ?');
$end = strpos($adminSource, ') {', $begin);
verifyReferral($begin !== false && $end !== false, 'percentage setting validation');
$invalid = eval('return static function ($step,$text,$photo=false) { $user=compact("step"); return '
    . substr($adminSource, $begin+4, $end-$begin-4) . '; };');
foreach (['0','15','100'] as $value) verifyReferral(!$invalid('setpercentage',$value), 'allowed rate');
foreach (['101','99999','-2','nan','10.5','',null] as $value) verifyReferral($invalid('setpercentage',$value), 'invalid rate');
verifyReferral(!$invalid('getdiscont','101') && !$invalid('setbanner',null,true), 'sibling fields unaffected');
foreach (['wallet','gateway','miniapp'] as $route) {
    commissionFixture($route);
    $pdo->exec("UPDATE affiliates SET porsant_one_buy='on_buy_porsant'");
    verifyReferral(activateReferral($route,$event) && $event['first'], 'first commission');
    mirzaNotifyReferral($event,['Channel_Report'=>1],null);
    verifyReferral($messages===3, 'localized first-only messages');
}
echo "Referral commissions: PASS ($checks checks)\n";
