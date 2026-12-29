<?php
// The production admin and cron branches run against SQLite with Telegram and external delivery stubbed.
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
function segment(string $source, string $from, string $until): string
{
    $start = strpos($source, $from);
    $end = strpos($source, $until, (int) $start);
    if ($start === false || $end === false) throw new RuntimeException("Missing $from");
    return substr($source, $start, $end - $start);
}
$root = dirname(__DIR__);
require_once $root . '/db/receipts.php';
$textbotlang = require $root . '/lang/fa.php';
$admin = file_get_contents($root . '/admin.php');
$handlers = 'if (false) {' . segment($admin, "} elseif (preg_match('/^Confirm_pay_", "} elseif (\$text == \$textbotlang['keyboard']['deleteProduct']")
    . segment($admin, "} elseif (preg_match('/^addbalamceuser_", '} elseif ($datain == "mainbalanceaccount"')
    . segment($admin, "} elseif (preg_match('/^removeresid_", "\n}\nif (isset(\$update[\"inline_query\"]))") . '}';
$cron = file_get_contents($root . '/cronbot/croncard.php');
$cron = substr($cron, strpos($cron, "if (!is_numeric(\$setting"));
function clearSelectCache($table = null) {}
function select($table, $fields, $where, $value, ...$args)
{
    global $pdo;
    $stmt = $pdo->prepare("SELECT $fields FROM $table WHERE $where = ?");
    $stmt->execute([$value]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}
function update($table, $field, $value, $where, $id): void
{
    global $pdo;
    $pdo->prepare("UPDATE $table SET $field=? WHERE $where=?")->execute([$value, $id]);
}
function step($step,$id) { update('user', 'step', $step, 'id', $id); }
function sendmessage(...$args) { $GLOBALS['messages'][] = $args; }
function Editmessagetext(...$args) { $GLOBALS['edits'][] = $args; }
function telegram($method, $args) { $GLOBALS['reports'][] = $method; }
function config_get(...$args) { return 10; }
function card_autoconfirm_allowed($owner) { return $GLOBALS['auto']; }
$functions = file_get_contents($root . '/function.php');
eval(segment($functions, 'function addBalance(', "require_once __DIR__ . '/db/discount_reservations.php';"));
$claim = segment($functions, 'function claimPaymentPaid(', 'function DirectPayment(');
eval(str_replace('function claimPaymentPaid(', 'function originalClaimPaymentPaid(', $claim));
function claimPaymentPaid($order, string $method, $ownerId = null, string $expected = 'Unpaid'): bool
{
    $GLOBALS['claims'][] = [$order,$method,$ownerId,$expected];
    return originalClaimPaymentPaid($order,$method,$ownerId,$expected);
}
function DirectPayment($order, $image = null): bool
{
    global $pdo, $delivery;
    check(!$pdo->inTransaction(), 'No lock during delivery');
    return $delivery && mirzaBeginDelivery($order) !== null;
}
function setupFixture(): void
{
    global $pdo, $edits, $messages, $reports, $claims, $delivery, $auto;
    $messages = $reports = $edits = $claims = [];
    $delivery = $auto = true;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE user (id TEXT PRIMARY KEY, username TEXT, Balance INTEGER, bottype TEXT, step TEXT, Processing_value TEXT, Processing_value_one TEXT)");
    $pdo->exec("INSERT INTO user VALUES ('7','owner',100,'0','home','',''), ('8','other',10,NULL,'home','',''), ('1','admin',0,NULL,'home','','')");
    $pdo->exec("CREATE TABLE invoice (id_invoice TEXT, id_user TEXT, id_payment TEXT, Status TEXT, username TEXT, price_product TEXT)");
    $pdo->exec("CREATE TABLE service_other (id INTEGER, id_user TEXT, id_payment TEXT, status TEXT, username TEXT, price TEXT)");
    $pdo->exec("CREATE TABLE payment_report (id INTEGER PRIMARY KEY, id_order TEXT, id_user TEXT, price TEXT,
        payment_Status TEXT, Payment_Method TEXT, bottype TEXT, at_updated TEXT, dec_not_confirmed TEXT, id_invoice TEXT)");
    $pdo->prepare("INSERT INTO payment_report VALUES (1,'test','7','50','waiting','cart to cart',NULL,?,'history',NULL)")
        ->execute([date('Y/m/d H:i:s',time()-180)]);
}
function reviewer() { return select('user', '*', 'id', '1'); }
function wallet() { return select('user', '*', 'id', '7')['Balance']; }
function receipt() { return select('payment_report', '*', 'id', 1); }
function adminAction(string $datain, string $text='', ?array $old=null, string $role='administrator'): void
{
    global $handlers, $pdo, $textbotlang;
    $adminrulecheck = ['rule'=>$role];
    $user = $old ?? reviewer();
    $from_id = '1';
    $username = 'admin';
    $message_id = $paymentreports = $callback_query_id = 1;
    $backadmin = $keyboardadmin = $text_inline = 'fixture';
    $setting = ['Channel_Report'=>'admin'];
    eval($handlers);
}
function cronAction(): void
{
    global $cron, $pdo, $textbotlang;
    $setting = ['timeauto_not_verify'=>1, 'Channel_Report'=>'admin'];
    $paymentreports = 1;
    eval($cron);
}
setupFixture();
adminAction('addbalamceuser_test');
$waiting = reviewer();
check($waiting['step'] === 'addbalancemanual' && receipt()['payment_Status'] === 'waiting' && wallet() === 100, 'Opening amount does not approve');
foreach (['0','-1','1.2','1e2','2147483648','99999999999',''] as $input) {
    adminAction('', $input);
    check(receipt()['payment_Status'] === 'waiting' && wallet() === 100 && reviewer()['step'] === 'addbalancemanual','Invalid amount');
}
adminAction('', '65');
$note = reviewer();
check($note['step'] === 'addbalancemanualnote' && receipt()['payment_Status'] === 'paid' && receipt()['price'] === '65' && wallet() === 165, 'Atomic edited amount');
check(str_starts_with(receipt()['dec_not_confirmed'], "history\n") && str_contains(receipt()['dec_not_confirmed'], 'admin=1'), 'Retained receipt history');
adminAction('', 'manual note');
$history = receipt()['dec_not_confirmed'];
adminAction('', 'repeated', $note);
adminAction('', '65', $waiting);
adminAction('reject_pay_test');
adminAction('Confirm_pay_test');
cronAction();
check(!$claims && wallet() === 165 && str_contains($history, 'manual note') && $history === receipt()['dec_not_confirmed'], 'No replay after credit or note');
foreach (['expire','Unpaid','reject','paid','processing','review'] as $state) {
    setupFixture();
    update('payment_report','payment_Status',$state,'id',1);
    adminAction('addbalamceuser_test');
    adminAction('reject_pay_test');
    adminAction('Confirm_pay_test');
    adminAction('removeresid_test');
    cronAction();
    check(receipt()['payment_Status'] === $state && !$claims && wallet() === 100, 'No state resurrection');
}
foreach (["UPDATE payment_report SET id_user='404'", "UPDATE user SET bottype='child' WHERE id='7'",
    "UPDATE payment_report SET Payment_Method='variza'", "UPDATE payment_report SET bottype='child'",
    "UPDATE payment_report SET price='0'", "UPDATE payment_report SET price='2147483648'",
    "UPDATE payment_report SET id_invoice='getconfigafterpay|legacy'",
    "INSERT INTO payment_report (id_order,id_user) VALUES ('test','8')",
    "INSERT INTO invoice VALUES ('a','8','test','unpaid','sample','50')",
    "INSERT INTO invoice VALUES ('a','7','test','unpaid','sample','50'),('b','7','test','unpaid','other','50')"] as $change) {
    setupFixture();
    $pdo->exec($change);
    adminAction('addbalamceuser_test');
    adminAction('Confirm_pay_test');
    adminAction('reject_pay_test');
    cronAction();
    check(reviewer()['step'] === 'home' && receipt()['payment_Status'] === 'waiting' && !$claims && wallet() === 100, 'Invalid payment or owner');
}
setupFixture();
$pdo->exec("INSERT INTO invoice VALUES ('a','7','test','unpaid','sample','50')");
adminAction('addbalamceuser_test');
check(reviewer()['step'] === 'home' && receipt()['payment_Status'] === 'waiting', 'No manual adjustment of linked purchase');
$pdo->exec('ALTER TABLE invoice ADD COLUMN discount_code TEXT');
adminAction('reject_pay_test');
check(receipt()['payment_Status'] === 'reject' && $pdo->query('SELECT Status FROM invoice')->fetchColumn() === 'Unsuccessful', 'Close the rejected draft and keep its invoice');
setupFixture();
adminAction('addbalamceuser_test');
update('payment_report','id_user','8','id',1);
adminAction('', '70');
check(receipt()['payment_Status'] === 'waiting' && select('user','Balance','id','8')['Balance'] === 10, 'Owner changed');
setupFixture();
adminAction('addbalamceuser_test');
adminAction('', '2147483647');
check(receipt()['payment_Status'] === 'waiting' && receipt()['dec_not_confirmed'] === 'history' && wallet() === 100, 'Overflow rolls back receipt and wallet');
$pdo->beginTransaction();
$pdo->exec("CREATE TRIGGER reject_update BEFORE UPDATE OF Balance ON user BEGIN SELECT RAISE(FAIL,'denied'); END");
check(!ReceiptReview::credit(ReceiptReview::waiting('test'), 70, 'manual'), 'Handle a failed wallet update');
check(receipt()['payment_Status'] === 'waiting' && receipt()['price'] === '50' && wallet() === 100 && $pdo->inTransaction(), 'Savepoint rollback');
$pdo->rollBack();
setupFixture();
adminAction('reject_pay_test');
adminAction('', 'reason');
check(receipt()['payment_Status'] === 'reject' && str_contains(receipt()['dec_not_confirmed'], "history\nrejected_by=1\nreason"), 'Reject with history');
setupFixture();
adminAction('removeresid_test');
check(receipt()['payment_Status'] === 'reject' && receipt()['price'] === '50', 'Remove from queue without deleting payment');
foreach (['admin','auto','exact'] as $mode) {
    setupFixture();
    if ($mode === 'auto') update('payment_report','Payment_Method','arze digital offline','id',1);
    adminAction('addbalamceuser_test');
    $stale = reviewer();
    if ($mode === 'auto') cronAction();
    elseif ($mode === 'exact') adminAction('', '50');
    else adminAction('Confirm_pay_test');
    adminAction('', '45', $stale);
    cronAction();
    adminAction('Confirm_pay_test');
    check($claims === [['test',receipt()['Payment_Method'],'7','waiting']] && wallet() === 155 && receipt()['payment_Status'] === 'paid', "Single claim with cashback $mode");
    check(str_starts_with(receipt()['dec_not_confirmed'],'history'), 'Original history');
}
setupFixture();
$delivery = false;
cronAction();
check(!$reports && !$messages && wallet() === 155 && receipt()['payment_Status'] === 'paid', 'Deposit and reward survive interruption before notification');
cronAction();
adminAction('Confirm_pay_test');
check(count($claims) === 1 && wallet() === 155 && !$messages, 'Interrupted notification does not cause another credit');
setupFixture();
$before = ReceiptReview::waiting('test');
$pdo->exec("CREATE TRIGGER reject_reward BEFORE UPDATE OF Balance ON user WHEN NEW.Balance > 150 BEGIN SELECT RAISE(FAIL,'denied'); END");
check(!ReceiptReview::claim($before, 'auto-confirm') && wallet() === 100 && receipt()['payment_Status'] === 'waiting'
    && receipt()['dec_not_confirmed'] === 'history', 'Failed reward rolls back note, principal and receipt');
$pdo->exec('DROP TRIGGER reject_reward');
check(ReceiptReview::claim($before,'auto-confirm') && wallet() === 155 && receipt()['payment_Status'] === 'paid'
    && receipt()['dec_not_confirmed'] === "history\nauto-confirm", 'Safe retry after rollback');
setupFixture();
$auto = false;
cronAction();
check(!$claims && wallet() === 100, 'Autoconfirm exclusions');
foreach (['cart to cart','arze digital offline'] as $offline) {
    setupFixture();
    update('payment_report','id_invoice','0|0','id',1);
    update('payment_report','Payment_Method',$offline,'id',1);
    $legacy = ReceiptReview::waiting('test');
    check($legacy && !$legacy['linked'], 'Legacy deposit visible to reviewer');
    cronAction();
    check(receipt()['payment_Status']==='waiting' && !$claims && wallet()===100, 'Never auto-confirm a legacy deposit');
    adminAction('Confirm_pay_test');
    adminAction('Confirm_pay_test');
    cronAction();
    check(receipt()['payment_Status']==='paid' && count($claims)===1 && wallet()===155, 'Explicit approval credits once');
    setupFixture();
    update('payment_report','id_invoice','0|0','id',1);
    update('payment_report','Payment_Method',$offline,'id',1);
    adminAction('reject_pay_test');
    check(receipt()['payment_Status']==='reject' && !$claims && wallet()===100, 'Manual rejection does not credit');
}
setupFixture();
update('payment_report','id_invoice','0|0','id',1);
$before = ReceiptReview::waiting('test');
update('payment_report','id_invoice',null,'id',1);
check(!ReceiptReview::claim($before, manual:true) && wallet()===100, 'Changed reference invalidates a prior decision');
foreach (['0|1','0|0 ','0|0|','|0','getconfigafterpay|missing','getextenduser|missing'] as $bad) {
    setupFixture();
    update('payment_report','id_invoice',$bad,'id',1);
    adminAction('Confirm_pay_test');
    cronAction();
    check(!ReceiptReview::waiting('test') && !$claims && wallet()===100, 'Unknown payment reference stays blocked');
}
setupFixture();
update('payment_report','id_invoice','0|0','id',1);
$pdo->exec("INSERT INTO invoice VALUES ('a','7','test','unpaid','sample','50')");
check(!ReceiptReview::waiting('test') && wallet()===100, 'Linked purchase cannot use legacy deposit fallback');
$optimize = segment($admin, '} elseif ($datain == "optimizebot"', '} elseif ($datain == "setlowbalancealert"');
check(!preg_match('/DELETE FROM (invoice|payment_report|service_other)|OPTIMIZE TABLE/i', $optimize), 'Preserve operational and financial history');
foreach (glob($root . '/lang/*.php') as $path) {
    $lang = require $path;
    check(str_contains(sprintf($lang['Admin']['report']['optimizeResult'], 0,0,0,0,0,0,0,321), '321'), 'Cleanup log count');
}
echo "receipts: PASS ($count checks)\n";
