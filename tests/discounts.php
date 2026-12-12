<?php
declare(strict_types=1);

require_once __DIR__ . '/../db/discount_reservations.php';
function clearSelectCache(...$args): void {}

error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});
function verifyDiscount(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
    echo "PASS: $test\n";
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE discountsell (id INTEGER PRIMARY KEY, codeDiscount TEXT, price TEXT DEFAULT '15',
    usedDiscount TEXT DEFAULT '0', limitDiscount TEXT DEFAULT '5', useuser TEXT DEFAULT '1',
    agent TEXT DEFAULT 'allusers', code_product TEXT DEFAULT 'all', code_panel TEXT DEFAULT '/all',
    usefirst TEXT DEFAULT '0', type TEXT DEFAULT 'all', time TEXT DEFAULT '0')");
$pdo->exec('CREATE TABLE discount (id INTEGER PRIMARY KEY, code TEXT)');
$pdo->exec('CREATE TABLE giftcodeconsumed (id INTEGER PRIMARY KEY, id_user TEXT, code TEXT)');
$pdo->exec("CREATE TABLE invoice (id_invoice TEXT PRIMARY KEY, id_user TEXT, username TEXT, Status TEXT,
    id_payment TEXT, discount_code TEXT, name_product TEXT DEFAULT 'plan', time_sell TEXT, notifctions TEXT DEFAULT '{\"volume\":false}')");
$pdo->exec("CREATE TABLE service_other (id INTEGER PRIMARY KEY, id_user TEXT, username TEXT,
    status TEXT, id_payment TEXT, type TEXT DEFAULT 'extend_user', time TEXT, value TEXT)");
$pdo->exec("CREATE TABLE payment_report (id_order TEXT, id_user TEXT, id_invoice TEXT, payment_Status TEXT,
    Payment_Method TEXT, time TEXT, bottype TEXT)");

function makeDiscount(string $code): array
{
    global $pdo;
    $pdo->prepare('INSERT INTO discountsell (codeDiscount) VALUES (?)')->execute([$code]);
    return $pdo->query('SELECT * FROM discountsell ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
}
function used(string $code): int
{
    global $pdo;
    $q = $pdo->prepare('SELECT usedDiscount FROM discountsell WHERE codeDiscount=?');
    $q->execute([$code]);
    return (int) $q->fetchColumn();
}
function draft(string $code, ?string $order, string $name, bool $old = true): void
{
    global $pdo;
    $row = makeDiscount($code);
    if (!consumeDiscountCode($code, '1', $row, 'buy')) throw new RuntimeException('coupon fixture');
    $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Status,id_payment,discount_code,time_sell)
        VALUES (?, '1', ?, 'unpaid', ?, ?, ?)")->execute([$code, $name, $order, $code, time() - ($old ? 90000 : 25)]);
    bindOrderDiscount('invoice', $code, '1', $code);
}
function payment(string $order, string $state = 'Unpaid', ?string $legacy = null, string $owner = '1'): void
{
    global $pdo;
    $pdo->prepare("INSERT INTO payment_report VALUES (?, ?, ?, ?, 'plisio', ?, NULL)")
        ->execute([$order, $owner, $legacy, $state, date('Y/m/d H:i:s', time() - 90000)]);
}
$quote = makeDiscount('independent');
verifyDiscount(consumeDiscountCode('independent', 1, $quote) && used('independent') === 1, 'reserve coupon atomically');
verifyDiscount(!consumeDiscountCode('independent', 1, $quote) && used('independent') === 1, 'recheck per-user limit');
releaseDiscountCode('independent', 1);
verifyDiscount(used('independent') === 1, 'rejected attempt has no authority over an earlier use');
verifyDiscount(consumeDiscountCode('independent', 2, $quote), 'another customer can reserve');
releaseDiscountCode('independent', 2);
releaseDiscountCode('independent', 2);
verifyDiscount(used('independent') === 1 && (int) $pdo->query('SELECT COUNT(*) FROM giftcodeconsumed')->fetchColumn() === 2, 'immediate failure compensates once and preserves history');
$pdo->exec("UPDATE discountsell SET limitDiscount='1' WHERE codeDiscount='independent'");
verifyDiscount(!consumeDiscountCode('independent', 2, $quote), 'last global redemption cannot be oversold');
$quote = makeDiscount('changed');
$pdo->exec("UPDATE discountsell SET price='12' WHERE codeDiscount='changed'");
verifyDiscount(!consumeDiscountCode('changed', 1, $quote), 'quote cannot use a stale price');
$pdo->exec("UPDATE discountsell SET time='1' WHERE codeDiscount='changed'");
verifyDiscount(!consumeDiscountCode('changed', 1), 'expired coupon');
makeDiscount('twice');
makeDiscount('twice');
verifyDiscount(!consumeDiscountCode('twice', 1), 'duplicate coupon configuration');
makeDiscount('first');
$pdo->exec("UPDATE discountsell SET usefirst='1' WHERE codeDiscount='first'");
$pdo->exec("INSERT INTO invoice (id_invoice,id_user,Status) VALUES ('old','1','active')");
verifyDiscount(!consumeDiscountCode('first', 1, null, 'buy') && consumeDiscountCode('first', 1, null, 'extend'), 'first-purchase restriction applies to purchases');

draft('live', 'p1', 'user-p1');
payment('p1');
verifyDiscount(!expirePendingPayment('p1', 2, 'plisio') && !expirePendingPayment('p1', 1, 'other')
    && !expirePendingPayment('p1', 1, 'plisio', 'Unpaid', 'expire', time() - 100000), 'owner, method and refreshed expiry guard');
$pdo->beginTransaction();
verifyDiscount(expirePendingPayment('p1', 1, 'plisio') && used('live') === 0 && $pdo->inTransaction(), 'nested expiry respects transaction');
$pdo->rollBack();
verifyDiscount(used('live') === 1 && $pdo->query("SELECT payment_Status FROM payment_report WHERE id_order='p1'")->fetchColumn() === 'Unpaid', 'caller rollback preserves coupon, payment and invoice');
$pdo->exec("CREATE TRIGGER broken BEFORE UPDATE OF usedDiscount ON discountsell WHEN NEW.codeDiscount='live'
    BEGIN SELECT RAISE(FAIL,'simulated failure'); END");
try {
    expirePendingPayment('p1', 1, 'plisio');
    throw new RuntimeException('Expected transaction failure');
} catch (PDOException $e) {
    verifyDiscount(!$pdo->inTransaction() && $pdo->query("SELECT Status FROM invoice WHERE id_invoice='live'")->fetchColumn() === 'unpaid'
        && $pdo->query("SELECT code FROM giftcodeconsumed WHERE code='live'")->fetchColumn() === 'live', 'failed decrement rolls back draft and receipt together');
}
$pdo->exec('DROP TRIGGER broken');
verifyDiscount(expirePendingPayment('p1', 1, 'plisio', 'Unpaid', 'expire', time() - 86400)
    && !expirePendingPayment('p1', 1, 'plisio') && used('live') === 0, 'direct expiry executes exactly once');
$closed = $pdo->query("SELECT * FROM invoice WHERE id_invoice='live'")->fetch(PDO::FETCH_ASSOC);
$meta = json_decode($closed['notifctions'], true);
verifyDiscount($closed['discount_code'] === null && $meta['volume'] === false && $meta['released_discount_code'] === 'live', 'metadata and coupon history retained');

foreach (['paid','processing','fulfilling','review','waiting'] as $state) {
    draft($state, $state, 'name-' . $state);
    payment($state, $state);
    verifyDiscount(!expirePendingPayment($state, 1, 'plisio') && used($state) === 1, 'no expiry for ' . $state);
}
verifyDiscount(expirePendingPayment('waiting', 1, 'plisio', 'waiting', 'reject') && used('waiting') === 0
    && !expirePendingPayment('waiting', 1, 'plisio', 'waiting', 'reject'), 'receipt rejection releases once');
draft('clash', 'overlap', 'payer');
payment('overlap');
payment('overlap', 'paid', null, '2');
verifyDiscount(!expirePendingPayment('overlap', 1, 'plisio') && used('clash') === 1, 'ambiguous payment IDs');
draft('oldbuy', null, 'older');
payment('legacy', 'Unpaid', 'getconfigafterpay|other|older');
draft('multiple', null, 'repeat');
payment('legacy1', 'Unpaid', 'getconfigafterpay|repeat');
payment('legacy2', 'paid', 'getconfigafterpay|repeat');
draft('abandoned', null, 'stale');
draft('recent', null, 'fresh', false);
verifyDiscount(expireAbandonedDiscountOrders(time() - 86400) === 1 && used('abandoned') === 0 && used('recent') === 1
    && used('oldbuy') === 1 && used('multiple') === 1, 'only confirmed stale unlinked drafts lose their reservation');
verifyDiscount(expirePendingPayment('legacy', 1, 'plisio') && used('oldbuy') === 0, 'unambiguous legacy purchase');
expirePendingPayment('legacy1', 1, 'plisio');
verifyDiscount(used('multiple') === 1, 'conflicting historic payments preserve reservation');
cancelPendingGatewayOrders('1');
verifyDiscount(used('recent') === 0 && used('multiple') === 1, 'new cart cancels only unlinked drafts');

makeDiscount('service');
$pdo->exec("UPDATE discountsell SET useuser='3' WHERE codeDiscount='service'");
foreach ([1 => 'paid', 2 => 'unpaid', 3 => 'processing'] as $id => $state) {
    if (!consumeDiscountCode('service', 1)) throw new RuntimeException('reservation setup');
    $value = json_encode(['id_order' => "old-$id", 'discount_code' => 'service', 'volumebuy' => 8]);
    $pdo->prepare("INSERT INTO service_other (id,id_user,username,value,status) VALUES (?,1,'reuse',?,?)")
        ->execute([$id, $value, $state === 'paid' ? 'processing' : $state]);
    bindOrderDiscount('service_other', $id, 1, 'service');
    if ($state === 'paid') $pdo->exec("UPDATE service_other SET status='paid' WHERE id=1");
}
payment('extend', 'Unpaid', 'getextenduser|reuse%old-2');
verifyDiscount(expirePendingPayment('extend', 1, 'plisio') && used('service') === 2
    && $pdo->query("SELECT status FROM service_other WHERE id=2")->fetchColumn() === 'failed', 'legacy renewal bound by exact historical order');
verifyDiscount(!releaseOrderDiscount('service_other', 1, 1) && !releaseOrderDiscount('service_other', 3, 1), 'paid and in-flight services protected');
$pdo->exec("UPDATE service_other SET status='failed' WHERE id=3");
verifyDiscount(releaseOrderDiscount('service_other', 3, 1) && releaseOrderDiscount('service_other', 3, 1)
    && used('service') === 1, 'wallet compensation leaves previous paid use intact');

makeDiscount('legacygift');
consumeDiscountCode('legacygift', 1);
$pdo->exec("INSERT INTO discount (code) VALUES ('legacygift')");
$pdo->exec("INSERT INTO invoice (id_invoice,id_user,Status,discount_code) VALUES ('gift',1,'Unsuccessful','legacygift')");
verifyDiscount(!releaseOrderDiscount('invoice','gift',1) && used('legacygift') === 1, 'legacy coupon sharing a wallet gift is not guessed');

// Exercise the cron loop against local fixtures, without the provider, Telegram or bot config.
require_once __DIR__ . '/../db/settlement.php';
$pdo->exec('ALTER TABLE payment_report ADD COLUMN id INTEGER');
$pdo->exec('ALTER TABLE payment_report ADD COLUMN price TEXT');
$pdo->exec('ALTER TABLE payment_report ADD COLUMN dec_not_confirmed TEXT');
$pdo->exec('CREATE TABLE user (id TEXT, username TEXT)');
$pdo->exec("INSERT INTO user VALUES ('1','fixture')");
$notifications = $settled = $reports = [];
function languagechange(): array
{
    return ['users'=>['Balance'=>['plisioExpired'=>'%s %s']], 'Admin'=>['reportgroup'=>['newPaymentPlisio'=>'%s %s %s']]];
}
function config_get(...$args): string { return '0'; }
function sendmessage($id, $text, ...$args): void { $GLOBALS['notifications'][] = $text; }
function telegram($method, $args): void { $GLOBALS['reports'][] = $args['text']; }
function statusplisio($id): array
{
    global $pdo;
    $item = ['txn_id'=>'ref-'.$id,'order_number'=>$id,'status'=>'completed'];
    if ($id === 'conflict') $item['order_number'] = 'someone-else';
    if ($id === 'bad-ref') $item['txn_id'] = 'ref-other';
    if (in_array($id, ['changed-ref','expired'], true)) $item['status'] = 'expired';
    if ($id === 'changed-ref') $pdo->exec("UPDATE payment_report SET dec_not_confirmed='other' WHERE id_order='changed-ref'");
    return ['data'=>['operations'=>$id === 'double' ? [$item,$item] : [$item]]];
}
function claimPaymentPaid($order, $method, $owner, string $expected = 'Unpaid', ?array $verified = null): bool
{
    global $pdo;
    if ($order !== $verified['id_order'] || $owner !== '1' || $method !== 'plisio') throw new RuntimeException('claim snapshot missing');
    $q = $pdo->prepare("UPDATE payment_report SET payment_Status='processing' WHERE id_order=? AND payment_Status=?");
    $q->execute([$order, $expected]);
    return $q->rowCount() === 1;
}
function DirectPayment($order, $image): bool
{
    $GLOBALS['settled'][] = $order;
    return $order === 'success';
}
foreach (['conflict','bad-ref','double','expired','changed-ref','uncertain','success'] as $index => $order) {
    $pdo->prepare("INSERT INTO payment_report (id,id_order,id_user,price,Payment_Method,payment_Status,dec_not_confirmed)
        VALUES (?,?,'1','50','plisio','Unpaid',?)")->execute([$index+1,$order,'ref-'.$order]);
}
$setting = ['Channel_Report'=>'local'];
$paymentreports = 'reports';
$cron = file_get_contents(__DIR__ . '/../cronbot/plisio.php');
$loop = strstr($cron, '$list_service =');
if (!$loop) throw new RuntimeException('Plisio loop missing');
eval($loop);
eval($loop);
verifyDiscount($settled === ['uncertain','success'] && $reports === ['fixture 1 50'], 'Plisio claims a unique matching operation only and reports successful settlement once');
verifyDiscount($notifications === ['expired 50'], 'stale or duplicate expiry notifications suppressed');
