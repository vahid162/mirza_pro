<?php
// Run actual wallet callbacks and settlement helpers against fresh in-memory orders only.
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
ini_set('error_log', '/dev/null');
$root = dirname(__DIR__);
require_once $root . '/db/checkouts.php';
require_once $root . '/db/discount_reservations.php';
require_once $root . '/db/settlement.php';
$textbotlang = require $root . '/lang/fa.php';
function segment($source, $from, $to) {
    $start = strpos($source, $from);
    $end = strpos($source, $to, (int) $start);
    if ($start === false || $end === false) throw new RuntimeException("Missing handler: $from");
    return substr($source, $start, $end - $start);
}
function check($ok, $why) {
    global $label, $checks;
    ++$checks;
    if (!$ok) throw new RuntimeException("$label: $why");
}
$functions = file_get_contents($root . '/function.php');
$index = file_get_contents($root . '/index.php');
eval(segment($functions, 'function invoiceBelongsToUser(', 'function cubepayFeeValue('));
eval(segment($functions, 'function deductBalance(', "require_once __DIR__ . '/db/discount_reservations.php';"));
foreach (['paidPanelResult','notifyPanelReview'] as $name) {
    if (!function_exists($name) && str_contains($functions,"function $name(")) {
        eval(segment($functions, "function $name(", "\n}") . "\n}");
    }
}
$handlers = segment($index, '} elseif ($datain == "confirmserivce"', "} elseif (preg_match('/changelink_")
    . segment($index, "} elseif (preg_match('/^extravolumebuy_", "} elseif (preg_match('/^changeloc_")
    . segment($index, "} elseif (preg_match('/^extratimebuy_", "} elseif (preg_match('/removeserviceuser_")
    . segment($index, '} elseif ($user[\'step\'] == "payment" && ($datain == "confirmandgetservice"', '} elseif ($datain == "aptdc")');
$wallet = eval('return static function ($datain, $user) {
    global $pdo, $ManagePanel, $textbotlang, $setting, $keyboard;
    $from_id = 1; $message_id = 2; $username = "buyer"; $first_name = "Customer"; $text_inline = "confirm";
    if (false) {' . $handlers . '}};');

function clearSelectCache(...$args) {}
function config_get(...$args) { return '0'; }
function sendmessage($id, $message, ...$args) { $GLOBALS['messages'][] = $message; }
function sendMessageService(...$args) { ++$GLOBALS['deliveries']; }
function deletemessage(...$args) {}
function Editmessagetext(...$args) {}
function jdate(...$args) { return 'date'; }
function usernameMethodKey($method) { return 'random'; }
function step($step, $id) { update('user', 'step', $step, 'id', $id); }
function rowExists($table, $where, $value) { return (bool) select($table, '*', $where, $value); }
function update($table, $field, $value, $where, $id) {
    $GLOBALS['pdo']->prepare("UPDATE $table SET $field=? WHERE $where=?")->execute([$value, $id]);
}
function select($table, $fields, $where, $value, ...$args) {
    if ($table === 'marzban_panel') return [
        'name_panel' => 'panel', 'code_panel' => 'p', 'type' => 'Marzban', 'status' => 'active',
        'status_extend' => 'on_extend', 'Methodextend' => 'renew', 'MethodUsername' => 'random',
        'config' => 'off', 'sublink' => 'onsublink', 'pricecustomtime' => '{"f":10}',
        'pricecustomvolume' => '{"f":10}', 'priceextravolume' => '{"f":10}', 'priceextratime' => '{"f":10}',
    ];
    if ($table === 'affiliates') return ['status_commission' => 'off'];
    $statement = $GLOBALS['pdo']->prepare("SELECT $fields FROM $table WHERE $where=?");
    $statement->execute([$value]);
    return $statement->fetch(PDO::FETCH_ASSOC);
}
class LocalCheckout extends PDO {
    // SQLite adaptation for MySQL syntax. Locking behavior is not simulated.
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace([' FOR UPDATE','BINARY ',' <=> ','INSERT IGNORE INTO'],
            ['', '', ' IS ', 'INSERT OR IGNORE INTO'], $query), $options);
    }
}
function fixture($kind) {
    global $pdo, $calls, $states, $deliveries, $messages;
    $calls = $states = $messages = [];
    $deliveries = 0;
    $pdo = new LocalCheckout('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec(<<<'SQL'
        CREATE TABLE user(id INTEGER,username,agent,Balance INTEGER,step,Processing_value,Processing_value_one,
            Processing_value_tow,Processing_value_four,affiliates,pricediscount,number);
        INSERT INTO user VALUES (1,'buyer','f',100,'payment','{"name_panel":"panel","id_invoice":"inv","code_product":"code"}',
            'code','acct','gift',NULL,0,'none');
        CREATE TABLE product(code_product,name_product,Location,agent,price_product,Volume_constraint,Service_time,status_product,one_buy_status);
        INSERT INTO product VALUES ('code','plan','panel','f',40,5,30,'active','0');
        CREATE TABLE config(scope TEXT,name TEXT,value TEXT,PRIMARY KEY(scope,name));
        CREATE TABLE payment_report(id_order TEXT,id_user INTEGER,id_invoice TEXT);
        CREATE TABLE invoice(id_invoice TEXT PRIMARY KEY,id_user INTEGER,username TEXT,time_sell,Service_location,
            name_product,price_product,Volume,Service_time,Status,note,refral,notifctions,discount_code,id_payment TEXT,uuid,user_info);
        CREATE TABLE service_other(id INTEGER PRIMARY KEY,id_user INTEGER,username,value,type,time,price,status,output,id_payment TEXT,payable_amount);
        CREATE TABLE discountsell(id INTEGER PRIMARY KEY, code_product,code_panel,codeDiscount,agent,type,time,limitDiscount,
            usedDiscount TEXT,useuser,usefirst,price);
        INSERT INTO discountsell VALUES (1,'code','p','gift','f','all',0,1,'0',1,0,25);
        CREATE TABLE giftcodeconsumed(id INTEGER PRIMARY KEY,id_user INTEGER,code);
        CREATE TABLE discount(id INTEGER PRIMARY KEY,code);
        SQL);
    if ($kind === 'extend_user') update('user', 'Processing_value_four', 'dis_gift', 'id', 1);
    if ($kind !== 'buy') {
        $pdo->exec("INSERT INTO invoice (id_invoice,id_user,username,Service_location,name_product,price_product,Volume,
            Service_time,Status) VALUES ('inv',1,'acct','panel','plan',30,5,30,'active')");
    }
}
$setting = ['Channel_Report' => '', 'scorestatus' => 0];
$keyboard = null;
$ManagePanel = new class {
    function DataUser(...$args) {
        global $kind, $case;
        if ($kind === 'buy') return [];
        if ($case === 'missing') return ['status'=>'active'];
        return ['username'=>'acct','status'=>'active','used_traffic'=>0,
            'data_limit'=>$case === 'unlimited' ? null : 1024 ** 3, 'expire'=>$case === 'unlimited' ? null : time()+86400];
    }
    function __call($method, $args) {
        global $pdo, $case, $calls, $states;
        $calls[] = $method;
        $table = $method === 'createUser' ? 'invoice' : 'service_other';
        $states[] = [$pdo->inTransaction(), $pdo->query("SELECT status FROM $table")->fetchColumn(),
            (int) $pdo->query('SELECT Balance FROM user')->fetchColumn()];
        return match ($case) {
            'exception' => throw new RuntimeException('private-detail'),
            'incomplete' => [],
            'mismatch' => ['status'=>'successful','username'=>'other'],
            'unknown' => ['status'=>false,'outcome_unknown'=>true,'msg'=>'private-detail'],
            'username-on-error' => ['status'=>false,'username'=>'acct','msg'=>'private-detail'],
            'conflict' => ['status'=>true,'outcome_unknown'=>true,'username'=>'acct'],
            'rejected' => ['status'=>$method === 'createUser' ? 'Unsuccessful' : false,'msg'=>'rejected'],
            'success','unlimited' => $method === 'createUser'
                ? ['username'=>'acct','status'=>'successful','configs'=>[],'subscription_url'=>'https://example.invalid/sub']
                : ['status'=>true,'msg'=>'ok'],
        };
    }
};

$checks = $cases = 0;
$orders = ['buy'=>['confirmandgetserviceDiscount','createUser'], 'extend_user'=>['confirmserdiscount','extend'],
    'extra_user'=>['extravolumebuy_inv_3','extra_volume'], 'extra_time_user'=>['extratimebuy_inv_3','extra_time']];
foreach ($orders as $kind => [$callback, $method]) {
    foreach (['success','rejected','unknown','exception','incomplete','conflict','username-on-error','mismatch','missing','unlimited'] as $case) {
        if ($case === 'mismatch' && $kind !== 'buy') continue;
        if (in_array($case,['missing','unlimited'],true) && $kind === 'buy') continue;
        ++$cases;
        $label = "$kind/$case";
        fixture($kind);
        $wallet($callback, select('user', '*', 'id', 1));
        if ($case === 'missing') {
            check(!$calls && (int) $pdo->query('SELECT Balance FROM user')->fetchColumn() === 100, 'charged on missing snapshot');
            continue;
        }
        $success = in_array($case,['success','unlimited'],true);
        $review = !$success && $case !== 'rejected';
        $table = $kind === 'buy' ? 'invoice' : 'service_other';
        $rows = $pdo->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
        check($calls === [$method] && $states === [[false,'processing',70]], 'write must follow committed reservation');
        check(!$pdo->inTransaction() && count($rows) === 1, 'missing or duplicate order');
        $state = $review ? 'review' : ($kind === 'buy' ? ($success ? 'active' : 'Unsuccessful') : ($success ? 'paid' : 'failed'));
        check(($rows[0]['Status'] ?? $rows[0]['status']) === $state, 'wrong order status');
        check((int) $pdo->query('SELECT Balance FROM user')->fetchColumn() === ($case === 'rejected' ? 100 : 70), 'wrong wallet');
        check($deliveries === (int) ($success && $kind === 'buy'), 'incorrect delivery');
        $coupon = (int) (in_array($kind,['buy','extend_user'],true) && $case !== 'rejected');
        check((int) $pdo->query('SELECT usedDiscount FROM discountsell')->fetchColumn() === $coupon, 'coupon count');
        check((int) $pdo->query("SELECT COUNT(*) FROM giftcodeconsumed WHERE code='gift'")->fetchColumn() === $coupon, 'coupon reservation');
        if ($review) {
            check(count($messages) === 1 && str_contains($messages[0], 'بررسی'), 'missing review notice');
            check(!str_contains(json_encode([$rows,$messages]), 'private-detail'), 'leaked panel detail');
            $wallet($callback, select('user', '*', 'id', 1));
            check(count($calls) === 1 && (int) $pdo->query('SELECT Balance FROM user')->fetchColumn() === 70, 'duplicate callback');
        }
    }
}
foreach (['invoice','service_other'] as $table) {
    foreach ([[],['status'=>'unsupported'],['status'=>null],['status'=>true,'outcome_unknown'=>true]] as $i=>$outcome) {
        ++$cases;
        $label = "finish/$table/$i";
        fixture('buy');
        $pdo->exec('UPDATE user SET Balance=70');
        if ($table === 'invoice') $pdo->exec("INSERT INTO invoice(id_invoice,id_user,price_product,Status) VALUES ('1',1,30,'processing')");
        else $pdo->exec("INSERT INTO service_other(id,id_user,price,status) VALUES (1,1,30,'processing')");
        check(finishWalletOrder($table,1,1,$outcome), 'cannot reconcile');
        check($pdo->query("SELECT status FROM $table")->fetchColumn() === 'review', 'unclear result must be held');
        check(!finishWalletOrder($table,1,1,['status'=>false]), 'review must not be reprocessed');
        check((int) $pdo->query('SELECT Balance FROM user')->fetchColumn() === 70, 'unexpected refund');
    }
}
echo "Wallet compatibility: PASS ($cases scenarios, $checks checks)\n";
