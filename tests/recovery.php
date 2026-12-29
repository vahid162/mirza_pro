<?php
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../db/checkouts.php';
require_once __DIR__ . '/../db/discount_reservations.php';
require_once __DIR__ . '/../db/settlement.php';
require_once __DIR__ . '/../db/recovery.php';
ini_set('error_log', '/dev/null');
set_error_handler(static function ($level, $msg) { throw new ErrorException($msg, 0, $level); });
function clearSelectCache(...$args) {}
// SQLite tests only state transitions. Concurrent row locks require InnoDB.
class RecoveryFixture extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace([' FOR UPDATE', 'RAND()'], ['', 'RANDOM()'], $query), $options);
    }
}
function verifyRecovery(bool $ok, string $test) {
    global $checks;
    if (!$ok) throw new RuntimeException("Recovery: $test");
    ++$checks;
}
function stateOf(string $query): string {
    return (string) $GLOBALS['pdo']->query($query)->fetchColumn();
}
function setupRecovery(string $state, string $type) {
    global $pdo, $started, $stamp;
    $pdo = new RecoveryFixture('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE payment_report(id INTEGER PRIMARY KEY, id_order TEXT, id_user TEXT, price TEXT,
        payment_Status TEXT, Payment_Method TEXT, bottype TEXT, at_updated TEXT, id_invoice TEXT);
        CREATE TABLE invoice(id_invoice TEXT PRIMARY KEY,id_user TEXT,id_payment TEXT,Status TEXT,
        username TEXT,price_product TEXT,bottype TEXT,payable_amount TEXT,time_sell TEXT);
        CREATE TABLE service_other(id INTEGER PRIMARY KEY,id_user TEXT,id_payment TEXT,status TEXT,
        username TEXT,price TEXT,value TEXT,type TEXT,output TEXT,payable_amount TEXT,time TEXT)");
    $wallet = $state === 'wallet';
    $link = $wallet ? null : 'order';
    $amount = $wallet ? null : '60';
    $target = $state === 'processing' ? 'unpaid' : 'processing';
    if (!$wallet) {
        $pdo->prepare("INSERT INTO payment_report VALUES (1,'order','7','60',?,'zarinpal',NULL,?,'none')")
            ->execute([$state, $stamp]);
    }
    $buy = $type === 'buy';
    $pdo->prepare("INSERT INTO invoice VALUES ('inv','7',?,?,'sample','100',NULL,?,?)")
        ->execute([$buy ? $link : null, $buy ? $target : 'active', $buy ? $amount : null, $started]);
    if (!$buy) {
        $pdo->prepare("INSERT INTO service_other VALUES (1,'7',?,?,'sample','100','{}',?,'',?,?)")
            ->execute([$link, $target, $type, $amount, $stamp]);
    }
}
$checks = 0;
date_default_timezone_set('UTC');
$started = 1700000000;
$stamp = (new DateTimeImmutable('@' . $started))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y/m/d H:i:s');
$now = $started + 1800;
foreach (['wallet', 'fulfilling', 'processing'] as $state) {
    foreach (['buy', 'extend_user', 'extra_user', 'extra_time_user'] as $type) {
        setupRecovery($state, $type);
        verifyRecovery(mirzaReviewStalledDeliveries($now - 1) === 0, "fresh $state $type");
        verifyRecovery(mirzaReviewStalledDeliveries($now) === 1, "stalled $state $type");
        verifyRecovery(mirzaReviewStalledDeliveries($now + 3600) === 0, 'idempotent');
        verifyRecovery(stateOf('SELECT Status FROM invoice') === ($type === 'buy' ? 'review' : 'active'), 'invoice');
        if ($type !== 'buy') verifyRecovery(stateOf('SELECT status FROM service_other') === 'review', 'service');
        if ($state !== 'wallet') {
            verifyRecovery(stateOf('SELECT payment_Status FROM payment_report') === 'review', 'payment');
            verifyRecovery(mirzaBeginDelivery('order') === null, 'no replay');
        } else {
            verifyRecovery(!finishWalletOrder($type === 'buy' ? 'invoice' : 'service_other',
                $type === 'buy' ? 'inv' : 1, '7', ['status' => false]), 'late result cannot refund');
        }
    }
}
foreach ([
    "UPDATE payment_report SET payment_Status='Unpaid'",
    "UPDATE payment_report SET payment_Status='waiting'",
    "UPDATE payment_report SET payment_Status='paid'",
    "UPDATE payment_report SET payment_Status='expire'",
    "UPDATE payment_report SET bottype='child'",
    "UPDATE payment_report SET at_updated='2023/11/31 00:00:00'",
    "UPDATE payment_report SET at_updated=NULL",
    "INSERT INTO payment_report SELECT 2,id_order,id_user,price,payment_Status,Payment_Method,NULL,at_updated,id_invoice FROM payment_report",
] as $change) {
    setupRecovery('fulfilling', 'buy');
    $pdo->exec($change);
    verifyRecovery(mirzaReviewStalledDeliveries($now) === 0 && stateOf('SELECT Status FROM invoice') === 'processing', 'exclude ambiguous, unpaid or completed');
}
foreach (["bottype='child'", "payable_amount='60'", "Status='unpaid'", "time_sell='invalid'", "id_payment='detached'"] as $change) {
    setupRecovery('wallet', 'buy');
    $pdo->exec("UPDATE invoice SET $change");
    verifyRecovery(mirzaReviewStalledDeliveries($now) === 0, 'exclude non-wallet');
}
setupRecovery('wallet', 'change_location');
verifyRecovery(mirzaReviewStalledDeliveries($now) === 0, 'unrelated service type');
setupRecovery('fulfilling', 'buy');
$pdo->exec("UPDATE invoice SET id_user='8'");
verifyRecovery(mirzaReviewStalledDeliveries($now) === 1
    && stateOf('SELECT Status FROM invoice') === 'processing'
    && stateOf('SELECT payment_Status FROM payment_report') === 'review', 'owner mismatch isolates payment');
setupRecovery('processing', 'buy');
$pdo->exec('DELETE FROM invoice');
verifyRecovery(mirzaReviewStalledDeliveries($now) === 1 && stateOf('SELECT payment_Status FROM payment_report') === 'review', 'unlinked historical payment');
setupRecovery('fulfilling', 'buy');
$pdo->exec("CREATE TRIGGER stop_review BEFORE UPDATE ON payment_report BEGIN SELECT RAISE(ABORT,'abort'); END");
$failed = false;
try { mirzaReviewStalledDeliveries($now); } catch (PDOException $e) { $failed = true; }
verifyRecovery($failed && !$pdo->inTransaction() && stateOf('SELECT Status FROM invoice') === 'processing'
    && stateOf('SELECT payment_Status FROM payment_report') === 'fulfilling', 'atomic rollback on failed transition');
// A later Marzban on-hold scan must not promote a disputed purchase.
// Run the actual cron body with no network or application configuration.
function config_all(string $scope): array { return ['on_hold_day' => 1, 'id_support' => 'dummy']; }
function getusers(...$args): array { return ['users' => [['username' => 'sample', 'status' => 'on_hold']]]; }
function sendmessage(...$args): void { $GLOBALS['reminders'][] = $args[0]; }
function scanHold() {
    global $pdo;
    $textbotlang = ['users' => ['notify' => ['onHoldReminder' => '%s %s %s']]];
    $source = file_get_contents(__DIR__ . '/../cronbot/on_hold.php');
    eval(substr($source, strpos($source, '$setting = config_all(')));
}
setupRecovery('fulfilling', 'buy');
$reminders = [];
$pdo->exec("CREATE TABLE marzban_panel(id INTEGER PRIMARY KEY,name_panel TEXT,type TEXT);
    INSERT INTO marzban_panel VALUES (1,'demo','marzban');
    ALTER TABLE invoice ADD COLUMN Service_location TEXT DEFAULT 'demo'");
scanHold();
verifyRecovery(!$reminders && stateOf('SELECT Status FROM invoice') === 'processing', 'hold ignores reservation');
verifyRecovery(mirzaReviewStalledDeliveries($now) === 1, 'mark reservation review');
scanHold();
verifyRecovery(!$reminders && stateOf('SELECT Status FROM invoice') === 'review', 'hold preserves dispute');
$pdo->exec("UPDATE invoice SET Status='active', Service_location='other'");
scanHold();
verifyRecovery(!$reminders, 'wrong panel');
$pdo->exec("INSERT INTO invoice (id_invoice,id_user,username,Status,time_sell) VALUES ('current','9','sample','active','1700000000');
    INSERT INTO invoice (id_invoice,id_user,username,Status,time_sell) VALUES ('dup','8','sample','active','1700000000')");
scanHold();
verifyRecovery(!$reminders, 'ambiguous account');
$pdo->exec("DELETE FROM invoice WHERE id_invoice='dup';
    INSERT INTO service_other (id,username,type) VALUES (9,'sample','change_location')");
scanHold();
verifyRecovery(!$reminders, 'transferred account');
$pdo->exec('DELETE FROM service_other');
scanHold();
scanHold();
verifyRecovery($reminders === ['9'] && stateOf("SELECT Status FROM invoice WHERE id_invoice='current'") === 'send_on_hold'
    && stateOf("SELECT Status FROM invoice WHERE id_invoice='inv'") === 'active', 'remind once for the exact account');
echo "Stalled delivery recovery: PASS ($checks checks)\n";
