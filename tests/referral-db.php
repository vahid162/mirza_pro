<?php
// Destructive scratch integration test. The harness copies this test into a
// disposable application root, connects through an isolated MariaDB socket,
// and destroys the entire scratch database afterwards.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || __DIR__ !== getcwd() || !is_file('config.php')
    || !is_file('mysql-case.php') || !is_file('db/referrals.php') || !is_file('db/referral_gifts.php')) exit(101);
date_default_timezone_set('Asia/Tehran');
error_reporting(E_ALL);
set_error_handler(static function ($n) {
    if (error_reporting() & $n) throw new RuntimeException('Unexpected warning');
    return false;
});
function referralAssert(bool $ok, string $test): void {
    if (!$ok) throw new UnexpectedValueException($test);
}
function referralKill(): never {
    posix_kill(getmypid(), SIGKILL);
    exit(102);
}
class ReferralStatement extends PDOStatement {
    protected function __construct() {}
    public function execute(?array $params = null): bool {
        $ok = parent::execute($params);
        $needle = match ($GLOBALS['cutoff'] ?? '') {
            'assignment' => 'UPDATE user SET affiliates = ?',
            'report' => 'INSERT INTO reagent_report',
            'claim' => 'UPDATE reagent_report SET get_gift = 1',
            'first-credit' => 'UPDATE user SET Balance = Balance +',
            default => null,
        };
        if ($needle !== null && str_starts_with($this->queryString, $needle)) {
            referralAssert($ok && $this->rowCount() === 1 && $GLOBALS['pdo']->inTransaction(), 'cutoff outside transaction');
            referralKill();
        }
        return $ok;
    }
}
class ReferralConnection extends PDO {
    public function commit(): bool {
        $ok = parent::commit();
        if ($ok && ($GLOBALS['cutoff'] ?? '') === 'committed') referralKill();
        return $ok;
    }
}
function referralWorker(callable $job): int {
    $pid = pcntl_fork();
    referralAssert($pid >= 0, 'fork');
    if ($pid) return $pid;
    try {
        global $pdo;
        require 'function.php';
        referralAssert($APIKEY === 'offline' && str_starts_with($dsn, 'mysql:unix_socket=/')
            && preg_match('/^mirza_test_recovery_[a-zA-Z0-9_]+$/D', $dbname)
            && $pdo->query('SELECT DATABASE()')->fetchColumn() === $dbname, 'unsafe scope');
        require_once 'db/referrals.php';
        require_once 'db/referral_gifts.php';
        $pdo = new ReferralConnection($dsn, $usernamedb, $passworddb, $options);
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout=6');
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ReferralStatement::class]);
        $job();
        referralAssert(!$pdo->inTransaction(), 'leaked transaction');
        exit(0);
    } catch (Throwable $e) {
        $failure = $e instanceof UnexpectedValueException ? $e->getMessage() : get_class($e);
        if ($e instanceof PDOException) $failure .= ' errno '.($e->errorInfo[1] ?? 0);
        fwrite(STDERR, "FAIL referral $failure ".basename($e->getFile()).':'.$e->getLine()."\n");
        exit(103);
    }
}
function waitReferral(int $pid, bool $killed = false): void {
    referralAssert(pcntl_waitpid($pid, $s) === $pid && ($killed
        ? pcntl_wifsignaled($s) && pcntl_wtermsig($s) === SIGKILL
        : pcntl_wifexited($s) && pcntl_wexitstatus($s) === 0), 'worker failed');
}
function runReferral(callable $job, bool $kill = false): void {
    waitReferral(referralWorker($job), $kill);
}
function raceReferrals(callable ...$jobs): void {
    $workers = [];
    foreach ($jobs as $job) {
        [$leader, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_timeout($leader, 8);
        stream_set_timeout($peer, 8);
        $pid = referralWorker(static function () use ($peer, $leader, $job) {
            fclose($leader);
            referralAssert(fwrite($peer, 'r') === 1 && fread($peer, 1) === 'g', 'barrier');
            $job();
        });
        fclose($peer);
        $workers[$pid] = $leader;
    }
    foreach ($workers as $leader) referralAssert(fread($leader, 1) === 'r', 'start');
    foreach ($workers as $leader) fwrite($leader, 'g');
    foreach ($workers as $pid=>$leader) { fclose($leader); waitReferral($pid); }
}
function referralSQL(string $sql, ...$args): PDOStatement {
    $q = $GLOBALS['pdo']->prepare($sql);
    $q->execute($args);
    return $q;
}
function referralValue(string $sql, ...$args) {return referralSQL($sql, ...$args)->fetchColumn();}
function fixtureUser(string $id): void {
    referralSQL("INSERT INTO user(id,limit_usertest,roll_Status,username,Processing_value,Processing_value_one,
        Processing_value_tow,Processing_value_four,step,number,Balance,User_Status,pagenumber,message_count,
        last_message_time,agent,affiliatescount,affiliates,namecustom,number_username,register,verify,cardpayment,score)
        VALUES (?,0,0,'fixture','','','','','home','0',500,'Active',1,0,0,'f',0,'0','test','100','none',0,0,0)", $id);
}
function joinFixture(string $buyer, string $ref): ?array {
    return mirzaRegisterReferral($buyer, $ref, ['verifybucodeuser'=>'onverify'], 'test');
}
function checkReferralPair(string $buyer, string $ref, bool $joined, bool $paid = false): void {
    $expected = $joined ? $ref : '0';
    referralAssert((int) referralValue("SELECT COUNT(*) FROM user WHERE id=? AND affiliates=? AND verify=? AND cardpayment=?",
        $buyer, $expected, (int)$joined, (int)$joined) === 1, 'membership/verification');
    referralAssert(mirzaReferralCount($ref) === (int)$joined && (int) referralValue(
        'SELECT affiliatescount FROM user WHERE id=?', $ref) === (int)$joined, 'counts');
    referralAssert((int) referralValue('SELECT COUNT(*) FROM reagent_report WHERE user_id=?', $buyer) === (int)$joined, 'membership report');
    if ($joined) referralAssert((int) referralValue('SELECT COUNT(*) FROM reagent_report WHERE user_id=? AND reagent=? AND get_gift=?',
        $buyer, $ref, (int)$paid) === 1, 'membership report state');
    referralAssert((int) referralValue("SELECT COUNT(*) FROM user WHERE id IN (?,?) AND Balance=?", $buyer, $ref, $paid ? 510 : 500) === 2, 'wallets');
}
try {
    $base = random_int(40000000000, 49999999900);
    $ids = array_map('strval', range($base, $base+16));
    runReferral(static function () use ($ids) {
        foreach ($ids as $id) fixtureUser($id);
        referralSQL("UPDATE affiliates SET Discount='onDiscountaffiliates',price_Discount='20'");
        referralAssert((int) referralValue('SELECT COUNT(*) FROM affiliates') === 1, 'gift policy fixture');
    });
    foreach (['assignment','report','committed'] as $i=>$point) {
        [$buyer,$ref] = array_slice($ids, $i*2, 2);
        runReferral(static function () use ($point,$buyer,$ref) {
            $GLOBALS['cutoff']=$point;
            joinFixture($buyer,$ref);
        }, true);
        runReferral(static function () use ($point,$buyer,$ref) {
            $saved = $point === 'committed';
            checkReferralPair($buyer,$ref,$saved);
            referralAssert((joinFixture($buyer,$ref) !== null) === !$saved && joinFixture($buyer,$ref) === null, 'registration replay');
            checkReferralPair($buyer,$ref,true);
        });
    }
    foreach (['claim','first-credit','committed'] as $i=>$point) {
        [$buyer,$ref] = array_slice($ids, $i*2, 2);
        runReferral(static function () use ($point,$buyer,$ref) {
            $GLOBALS['cutoff']=$point;
            mirzaClaimReferralGift($buyer,$ref);
        }, true);
        runReferral(static function () use ($point,$buyer,$ref) {
            $saved = $point === 'committed';
            checkReferralPair($buyer,$ref,true,$saved);
            referralAssert(mirzaClaimReferralGift($buyer,$ref)['state'] === ($saved ? 'claimed' : 'paid')
                && mirzaClaimReferralGift($buyer,$ref)['state'] === 'claimed', 'claim replay');
            checkReferralPair($buyer,$ref,true,true);
        });
    }
    [$a,$b,$ref,$other,$c] = array_slice($ids,6,5);
    raceReferrals(static fn()=>joinFixture($a,$ref), static fn()=>joinFixture($b,$ref));
    runReferral(static function () use ($a,$b,$ref) {
        referralAssert(mirzaReferralCount($ref) === 2 && (int) referralValue('SELECT affiliatescount FROM user WHERE id=?',$ref) === 2
            && (int) referralValue('SELECT COUNT(*) FROM reagent_report WHERE user_id IN (?,?) AND reagent=?',$a,$b,$ref) === 2, 'shared referrer increments');
    });
    raceReferrals(static fn()=>mirzaClaimReferralGift($a,$ref), static fn()=>mirzaClaimReferralGift($a,$ref));
    raceReferrals(static fn()=>mirzaClaimReferralGift($a,$ref), static fn()=>mirzaClaimReferralGift($b,$ref));
    runReferral(static function () use ($a,$b,$ref) {
        referralAssert((int) referralValue('SELECT Balance FROM user WHERE id=?',$ref) === 520
            && (int) referralValue('SELECT COUNT(*) FROM user WHERE id IN (?,?) AND Balance=510',$a,$b) === 2
            && (int) referralValue('SELECT COUNT(*) FROM reagent_report WHERE user_id IN (?,?) AND get_gift=1',$a,$b) === 2, 'concurrent gifts');
    });
    raceReferrals(static fn()=>joinFixture($c,$ref), static fn()=>joinFixture($c,$other));
    runReferral(static function () use ($c,$ref,$other) {
        $winner = (string)referralValue('SELECT affiliates FROM user WHERE id=?',$c);
        referralAssert(in_array($winner, [$ref,$other],true)
            && (int) referralValue('SELECT COUNT(*) FROM reagent_report WHERE user_id=? AND reagent=?',$c,$winner) === 1
            && mirzaReferralCount($ref) + mirzaReferralCount($other) === 3
            && (int) referralValue('SELECT SUM(affiliatescount) FROM user WHERE id IN (?,?)',$ref,$other) === 3, 'competing referrals');
    });
    runReferral(static function () use ($ids) {
        [$buyer,$ref,$other,$old,$payer,$deposit] = array_slice($ids,11,6);
        referralAssert(joinFixture($buyer,$ref) !== null,'register rollback fixture');
        referralSQL('UPDATE user SET Balance=2147483647 WHERE id=?',$buyer);
        $failed = false;
        try { mirzaClaimReferralGift($buyer,$ref); } catch (RuntimeException $e) { $failed = true; }
        referralAssert($failed && !$GLOBALS['pdo']->inTransaction(),'expected wallet failure');
        referralSQL('UPDATE user SET Balance=500 WHERE id=?',$buyer);
        checkReferralPair($buyer,$ref,true);
        referralAssert(mirzaClaimReferralGift($buyer,$ref)['state'] === 'paid','retry after wallet failure');
        checkReferralPair($buyer,$ref,true,true);

        referralSQL("INSERT INTO reagent_report(user_id,get_gift,time,reagent) VALUES (?,0,?,?)",$old,date('Y/m/d H:i:s'),$other);
        referralAssert(joinFixture($old,$ref) === null && joinFixture($old,$other) === null,'historic report protected');
        referralSQL('UPDATE user SET affiliates=? WHERE id=?',$ref,$old);
        referralAssert(mirzaClaimReferralGift($old,$ref)['state'] === 'mismatch'
            && mirzaClaimReferralGift($old,$other)['state'] === 'missing'
            && (int)referralValue('SELECT COUNT(*) FROM reagent_report WHERE user_id=? AND reagent=? AND get_gift=0',$old,$other) === 1
            && (int)referralValue('SELECT COUNT(*) FROM user WHERE id IN (?,?) AND Balance=500',$old,$other) === 2
            && (int)referralValue('SELECT Balance FROM user WHERE id=?',$ref) === 510, 'mismatched gift blocked');
        referralAssert(mirzaReferralCount($ref) === 2 && (int)referralValue('SELECT affiliatescount FROM user WHERE id=?',$ref) === 1, 'count ignores stale counter');

        $id = bin2hex(random_bytes(6));
        referralSQL("INSERT INTO invoice(id_invoice,id_user,username,Status,id_payment,time_sell,notifctions,price_product,name_product)
            VALUES (?,?,?,'active',NULL,?,'{}',110,'paid plan')",$id,$payer,'fixture'.$id,time());
        referralSQL("INSERT INTO payment_report(id_user,id_order,time,at_updated,price,payment_Status,Payment_Method,id_invoice)
            VALUES (?,?,?,?,'60','paid','zarinpal','none')",$deposit,bin2hex(random_bytes(6)),date('Y/m/d H:i:s'),date('Y/m/d H:i:s'));
        referralAssert(joinFixture($payer,$other) === null && joinFixture($deposit,$other) === null,'previous order/payment');
        referralAssert((int) referralValue('SELECT COUNT(*) FROM reagent_report WHERE user_id IN (?,?)',$payer,$deposit) === 0,'no new reports');
    });
    echo 'PASS referral_kills=6 races=4 wallet_rollback=1 historic_mismatch=1';
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL referral integration\n");
    exit(1);
}
