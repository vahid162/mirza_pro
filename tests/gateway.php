<?php
// Synthetic gateway tests. No production config, API clients or network access.
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
ini_set('error_log', '/dev/null');
require_once __DIR__ . '/../db/checkouts.php';
require_once __DIR__ . '/../db/discount_reservations.php';
require_once __DIR__ . '/../db/settlement.php';
$source = file_get_contents(__DIR__ . '/../function.php');
function loadSegment(string $start, string $end): void
{
    global $source;
    $left = strpos($source, $start);
    $right = strpos($source, $end, $left);
    if ($left === false || $right === false) throw new RuntimeException("Missing $start");
    eval(substr($source, $left, $right - $left));
}
loadSegment('function deductBalance(', "require_once __DIR__ . '/db/discount_reservations.php';");
loadSegment('function claimPaymentPaid(', 'function plisio(');
$textbotlang = require __DIR__ . '/../lang/fa.php';
$count = 0;
function check($ok, string $case): void
{
    global $count;
    if (!$ok) throw new RuntimeException($case);
    ++$count;
}
function clearSelectCache($table = null): void {}
function isTelegramChatIdEmpty($id): bool { return empty($id); }
function config_all(...$args): array { return ['scorestatus' => '0', 'Channel_Report' => '']; }
function config_get(...$args) { return '0'; }
function select($table, ...$args): array
{
    if ($table === 'marzban_panel') return ['code_panel' => '11', 'name_panel' => 'demo', 'Methodextend' => 'renew'];
    if ($table === 'user') return ['Balance' => balance()];
    if ($table === 'admin') return [];
    throw new RuntimeException('Unexpected lookup ' . $table);
}
function sendmessage(...$args): void
{
    global $pdo;
    check(!$pdo->inTransaction(), 'Notifications after commit');
}
function jdate(...$args): string { return 'fixture'; }
function balance(): int
{
    global $pdo;
    return (int) $pdo->query("SELECT Balance FROM user WHERE id = '7'")->fetchColumn();
}
function state(): string
{
    global $pdo;
    return $pdo->query('SELECT payment_Status FROM payment_report WHERE id = 1')->fetchColumn();
}
function setupFixture(): void
{
    global $pdo, $ManagePanel;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE user (id TEXT PRIMARY KEY, username TEXT, Balance INTEGER, bottype TEXT, agent TEXT)");
    $pdo->exec("INSERT INTO user VALUES ('7','owner',100,NULL,'f'), ('8','other',10,NULL,'f')");
    $pdo->exec("CREATE TABLE payment_report (id INTEGER PRIMARY KEY, id_order TEXT COLLATE NOCASE,
        id_user TEXT, price TEXT, payment_Status TEXT, Payment_Method TEXT, bottype TEXT, at_updated TEXT,
        dec_not_confirmed TEXT COLLATE NOCASE, id_invoice TEXT)");
    $pdo->exec("INSERT INTO payment_report VALUES (1,'order','7','60','Unpaid','zarinpal',NULL,NULL,'ref','none')");
    $pdo->exec("CREATE TABLE invoice (id_invoice TEXT PRIMARY KEY, id_user TEXT, id_payment TEXT, Status TEXT,
        username TEXT, price_product TEXT, bottype TEXT, discount_code TEXT, Service_location TEXT, name_product TEXT,
        Service_time TEXT, Volume TEXT, payable_amount TEXT)");
    $pdo->exec("CREATE TABLE service_other (id INTEGER, id_user TEXT, id_payment TEXT, status TEXT, username TEXT,
        price TEXT, value TEXT, type TEXT, output TEXT, payable_amount TEXT)");
    $pdo->exec("CREATE TABLE product (code_product TEXT, Location TEXT, name_product TEXT, agent TEXT,
        Service_time TEXT, Volume_constraint TEXT, price_product TEXT)");
    $pdo->exec("INSERT INTO product VALUES ('sku','demo','test','f','10','3','100')");
    $ManagePanel = new class {
        public $result = ['status' => true];
        public int $calls = 0;
        public function __call($method, $args)
        {
            global $pdo;
            ++$this->calls;
            check(!$pdo->inTransaction() && state() === 'fulfilling', 'Panel after commit');
            if ($this->result instanceof Throwable) throw $this->result;
            return $this->result;
        }
    };
}
function linked(string $type = 'buy'): void
{
    global $pdo;
    $pdo->exec("INSERT INTO invoice VALUES ('inv','7','order','unpaid','sample','100',NULL,NULL,'demo','test','10','3','60')");
    if ($type === 'buy') return;
    $pdo->exec("UPDATE invoice SET Status='active', id_payment=NULL");
    $pdo->prepare("INSERT INTO service_other VALUES (1,'7','order','unpaid','sample','100',?,?,NULL,'60')")
        ->execute([json_encode(['code_product' => 'sku', 'day' => 3, 'volume_value' => 1]), $type]);
}
function claim(): bool { return claimPaymentPaid('order', 'zarinpal', 7); }

setupFixture();
check(!DirectPayment('order') && balance() === 100, 'Unclaimed order cannot credit');
check(!claimPaymentPaid('order', 'plisio', 7) && !claimPaymentPaid('order', 'zarinpal', 8), 'Wrong method or owner');
check(!claimPaymentPaid('ORDER', 'zarinpal', 7), 'Case-insensitive DB cannot alias an order');
check(!mirzaGatewayOrder('zarinpal', 'REF', true) && !mirzaGatewayOrder('plisio', 'ref', true), 'Exact provider identity');
$old = mirzaGatewayOrder('zarinpal', 'ref', true);
$pdo->exec("UPDATE payment_report SET price = '61'");
check(!claimPaymentPaid('order', 'zarinpal', 7, verified: $old), 'Stale provider snapshot');
$pdo->exec("UPDATE payment_report SET price = '60'");
$pdo->beginTransaction();
check(claim() && $pdo->inTransaction() && state() === 'processing', 'Outer transaction retained');
$pdo->rollBack();
check(state() === 'Unpaid', 'Outer rollback');
check(claim() && !claim() && DirectPayment('order') && state() === 'paid' && balance() === 160, 'One wallet deposit');
check(!claim() && !DirectPayment('order') && balance() === 160, 'Replay blocked');
foreach (['paid', 'reject', 'expire', 'waiting', 'review', 'processing', 'fulfilling'] as $state) {
    setupFixture();
    $pdo->prepare("UPDATE payment_report SET payment_Status=?")->execute([$state]);
    check(!claim() && !claimPaymentPaid('order', 'zarinpal', 7, $state), 'Disallowed state ' . $state);
}
setupFixture();
$pdo->exec("UPDATE payment_report SET Payment_Method='cart to cart'");
check(!claimPaymentPaid('order', 'cart to cart', 7), 'Must receive receipt before approval');
$pdo->exec("UPDATE payment_report SET payment_Status='waiting'");
check(claimPaymentPaid('order', 'cart to cart', 7, 'waiting') && DirectPayment('order'), 'Manual approval');
setupFixture();
$pdo->exec("INSERT INTO payment_report VALUES (2,'order','8','999','Unpaid','zarinpal','other',NULL,'ref','none')");
check(!claim() && !mirzaGatewayOrder('zarinpal', 'ref', true) && state() === 'Unpaid', 'Duplicate and mixed bot references rejected');
$pdo->exec("UPDATE payment_report SET id_order='second' WHERE id=2");
check(!claimPaymentPaid('second', 'zarinpal', 8), 'Reseller orders rejected');
foreach (['-1', '0', '1e3', '23x', '2147483648'] as $bad) {
    $pdo->prepare('UPDATE payment_report SET price=?')->execute([$bad]);
    check(!claim(), 'Invalid amount');
}
setupFixture();
$pdo->exec("UPDATE payment_report SET id_invoice='getconfigafterpay|missing'");
check(claim() && !DirectPayment('order') && state() === 'review' && balance() === 100, 'Detached purchase is not a top-up');
setupFixture();
$pdo->exec("UPDATE user SET Balance=2147483647 WHERE id='7'");
check(claim(), 'Claim before failed wallet update');
try {
    DirectPayment('order');
    check(false, 'Wallet overflow must fail');
} catch (RuntimeException $error) {
    check(state() === 'processing' && !claim() && balance() === 2147483647, 'Wallet failure rolled back atomically');
}

foreach ([
    "UPDATE invoice SET id_user='8'",
    "UPDATE invoice SET Status='active'",
    "UPDATE invoice SET payable_amount='2'",
    "UPDATE invoice SET bottype='other'",
    "UPDATE payment_report SET id_invoice='getconfigafterpay|wrong'",
    "INSERT INTO service_other VALUES (1,'7','order','unpaid','sample','100','{}','extra_user',NULL,'60')",
] as $change) {
    setupFixture();
    linked();
    $pdo->exec($change);
    check(claim() && !DirectPayment('order') && state() === 'review' && balance() === 100
        && !$ManagePanel->calls, 'Wrong owner, bot, amount, state or ambiguous target');
}
setupFixture();
linked();
check(claim(), 'Purchase claim');
$ctx = mirzaBeginDelivery('order');
check($ctx && balance() === 60 && state() === 'fulfilling', 'Reserve mixed payment before panel call');
check(!claim() && !DirectPayment('order') && balance() === 60 && !$ManagePanel->calls, 'Interrupted delivery must not repeat');
check(mirzaFinishDelivery($ctx, 'success') && !mirzaFinishDelivery($ctx, 'failed')
    && state() === 'paid' && balance() === 60 && $pdo->query('SELECT Status FROM invoice')->fetchColumn() === 'active',
    'Late competing outcome cannot refund an activated service');
setupFixture();
linked();
$pdo->exec("UPDATE user SET Balance=12 WHERE id='7'");
check(claim() && !DirectPayment('order') && state() === 'paid' && balance() === 72 && !$ManagePanel->calls, 'Return provider amount on insufficient funds');
check(!DirectPayment('order') && balance() === 72, 'Insufficient funds compensation once');
foreach (['buy', 'extend_user', 'extra_user', 'extra_time_user'] as $type) {
    setupFixture();
    linked($type);
    $ManagePanel->result = ['status' => false];
    check(claim() && !DirectPayment('order') && state() === 'paid' && balance() === 160,
        'Definite refusal refunds order price once ' . $type);
    check(!DirectPayment('order') && $ManagePanel->calls === 1 && balance() === 160, 'No repeated compensation ' . $type);
    foreach ([[], new RuntimeException('timeout'), ['status' => false, 'outcome_unknown' => true]] as $failure) {
        setupFixture();
        linked($type);
        $ManagePanel->result = $failure;
        check(claim() && !DirectPayment('order') && state() === 'review' && balance() === 60, 'Ambiguous outcome ' . $type);
        check(!claim() && !DirectPayment('order') && $ManagePanel->calls === 1, 'No repeat on unknown outcome ' . $type);
    }
    if ($type === 'buy') continue;
    setupFixture();
    linked($type);
    check(claim() && DirectPayment('order') && state() === 'paid' && balance() === 60
        && $pdo->query('SELECT status FROM service_other')->fetchColumn() === 'paid', 'Service delivered ' . $type);
    check(!claim() && !DirectPayment('order') && $ManagePanel->calls === 1, 'Service delivered exactly once ' . $type);
}
setupFixture();
linked('extend_user');
$pdo->exec("UPDATE invoice SET id_user='8'");
check(claim() && !DirectPayment('order') && state() === 'review' && balance() === 100 && !$ManagePanel->calls, 'Reject reassigned service');
check(mirzaDeliveryOutcome(['status' => 'successful', 'username' => 'other'], 'sample') === 'review', 'Unexpected panel account');
echo "PASS $count gateway checks\n";
