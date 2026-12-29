<?php
// Execute only the relevant webhook branches against in-memory fixtures. No config, Telegram or panel access.
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../db/referrals.php';
set_error_handler(static function ($n, $text, $file, $line) { throw new ErrorException($text, 0, $n, $file, $line); });
function section(string $src, string $first, string $next): string {
    $from = strpos($src, $first);
    $until = strpos($src, $next, (int) $from);
    if ($from === false || $until === false) throw new RuntimeException("Handler not found: $first");
    return substr($src, $from, $until - $from);
}
$index = file_get_contents(__DIR__ . '/../index.php');
$functions = file_get_contents(__DIR__ . '/../function.php');
foreach (['step', 'check_active_btn'] as $name) {
    eval(section($functions, "function $name(", "\nfunction "));
}
$start = section($index, '$returningReferral = false;', '} elseif ($text == "version")') . '}';
$trial = section($index, '$testUnavailable = static function', 'if (in_array(usernameMethodKey(');
$textbotlang = require __DIR__ . '/../lang/fa.php';
$count = 0;
function checkStart(bool $passed, string $case): void {
    global $count;
    if (!$passed) throw new RuntimeException("FAIL: $case");
    ++$count;
}
class StartDB extends PDO {
    public int $historyReads = 0;
    public function prepare(string $sql, array $opts = []): PDOStatement|false {
        if (str_contains($sql, 'FROM invoice')) ++$this->historyReads;
        return parent::prepare($sql, $opts);
    }
}
function setupStart(int $ref = 0): void {
    global $pdo;
    $pdo = new StartDB('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE user(id TEXT PRIMARY KEY, affiliates INTEGER, username TEXT, affiliatescount INTEGER DEFAULT 0,
        Balance INTEGER DEFAULT 50, verify INTEGER DEFAULT 1, cardpayment INTEGER DEFAULT 0, bottype TEXT, roll_Status INTEGER DEFAULT 1, joinchannel TEXT DEFAULT 'active',
        step TEXT DEFAULT 'home', Processing_value TEXT DEFAULT '0', Processing_value_one TEXT DEFAULT 'old',
        Processing_value_tow TEXT DEFAULT 'old', Processing_value_four TEXT DEFAULT 'old', limit_usertest INTEGER DEFAULT 1, number TEXT DEFAULT 'none');
        INSERT INTO user(id,affiliates,username) VALUES ('1',$ref,'buyer'),('2',0,'first'),('3',0,'second');
        CREATE TABLE reagent_report(user_id TEXT UNIQUE, get_gift INTEGER, time TEXT, reagent TEXT);
        CREATE TABLE invoice(id_user TEXT,name_product TEXT,Status TEXT);
        CREATE TABLE payment_report(id_user TEXT,payment_Status TEXT);
        CREATE TABLE marzban_panel(TestAccount TEXT, code_panel TEXT, hide_user TEXT)");
}
function clearSelectCache(...$args) {}
function sendmessage($to, $text, $buttons, $format) {
    if ($GLOBALS['pdo']->inTransaction()) throw new RuntimeException('Notification before commit');
    if (!empty($GLOBALS['interrupt'])) throw new RuntimeException('Delivery interrupted');
    $GLOBALS['messages'][] = [(string) $to, $text, $buttons];
}
function channel($ids) { return $ids; }
function rowExists($t, $k, $id) { return (bool) select($t, '*', $k, $id, 'select'); }
function select($t, $fields, $k, $v, $action) {
    if ($t === 'channels') return ['remark'=>'test', 'linkjoin'=>'https://example.invalid'];
    $q = $GLOBALS['pdo']->prepare("SELECT $fields FROM $t WHERE $k = ?");
    $q->execute([$v]);
    return $action === 'count' ? count($q->fetchAll()) : $q->fetch(PDO::FETCH_ASSOC);
}
function update($t, $k, $v, $where, $id) {
    $GLOBALS['pdo']->prepare("UPDATE $t SET $k = ? WHERE $where = ?")->execute([$v, $id]);
}
function account($id = '1') { return select('user', '*', 'id', $id, 'select'); }
function dispatchStart(string $text, array $flags = [], int $visibleTrials = 0): ?string {
    global $pdo, $textbotlang, $messages, $start, $trial;
    $messages = $admin_ids = [];
    $from_id = '1';
    $username = 'buyer';
    $user = account();
    $setting = $flags + ['verifystart'=>'onverify','verifybucodeuser'=>'off','roll_Status'=>'rolleon',
        'Bot_Status'=>'on','id_support'=>'support','get_number'=>'off',
        'keyboardmain'=>'{"keyboard":[[{"text":"text_affiliates"},{"text":"text_sell"},{"text":"text_usertest"}]]}'];
    $datain = '';
    $channels_id = ['channel'];
    $keyboard = 'menu';
    $confrimrolls = 'rules';
    $keyboard_buy = 'buy';
    $list_marzban_panel_users = ['inline_keyboard'=>[[['text'=>'panel','callback_data'=>'location_12']]]];
    $list_marzban_panel_usertest = ['inline_keyboard'=>array_fill(0, $visibleTrials + 1, [])];
    return eval(($text === '/free' ? $trial : $start) . ' return $text;');
}
$menu = [['1', $textbotlang['users']['text_start'], 'menu']];
foreach (['same','other','paid','order'] as $case) {
    $ref = in_array($case, ['same','other']) ? 2 : 0;
    setupStart($ref);
    if ($case === 'paid') $pdo->exec("INSERT INTO payment_report VALUES ('1','paid')");
    if ($case === 'order') $pdo->exec("INSERT INTO invoice VALUES ('1','plan','active')");
    $panel = json_encode(['name_panel'=>'panel']);
    update('user','Processing_value',$panel,'id','1');
    foreach ([1,2] as $attempt) {
        dispatchStart($case === 'other' ? '/start 3' : '/start 2');
        checkStart($messages === $menu && account()['step'] === 'home', "$case shows menu $attempt");
        checkStart(account()['affiliates'] === $ref && account('2')['affiliatescount'] === 0
            && account('3')['affiliatescount'] === 0 && !$pdo->query("SELECT COUNT(*) FROM reagent_report")->fetchColumn(), "$case attribution");
        checkStart(account()['Processing_value'] === $panel && account()['Processing_value_one'] === '0'
            && account()['Processing_value_tow'] === '0' && account()['Processing_value_four'] === '0', "$case keep picker only");
        checkStart($pdo->query("SELECT SUM(Balance) FROM user")->fetchColumn() === 150, "$case balances");
    }
    checkStart($pdo->historyReads === ($ref ? 0 : 2), "$case history checks");
}
foreach (['{"name_panel":"panel","discount":"old"}','{"name_panel":"hidden"}','invalid','0'] as $stale) {
    setupStart(2);
    update('user','Processing_value',$stale,'id','1');
    dispatchStart('/start 2');
    checkStart(account()['Processing_value'] === '0', 'Discard stale context');
}
setupStart();
$pdo->exec("INSERT INTO invoice VALUES ('1','سرویس تست','active'),('1','plan','Unsuccessful'),('1','plan','unpaid')");
dispatchStart('/start 2');
checkStart(account()['affiliates'] === 2 && account('2')['affiliatescount'] === 1 && count($messages) === 2, 'First eligible referral');
dispatchStart('/start 3');
checkStart($messages === $menu && account()['affiliates'] === 2 && account('2')['affiliatescount'] === 1
    && account('3')['affiliatescount'] === 0 && $pdo->query('SELECT COUNT(*) FROM reagent_report')->fetchColumn() === 1, 'No repeat registration');
// A detached legacy report is never consumed or overwritten by another link.
foreach ([0,1] as $gift) {
    foreach ([2,3] as $candidate) {
        setupStart();
        $pdo->exec("INSERT INTO reagent_report VALUES ('1',$gift,'legacy','2')");
        dispatchStart("/start $candidate");
        checkStart($messages === $menu && !account()['affiliates'] && !account((string)$candidate)['affiliatescount']
            && $pdo->query("SELECT get_gift,time,reagent FROM reagent_report")->fetchAll(PDO::FETCH_NUM) === [[$gift,'legacy','2']], 'Detached report preserved');
    }
}
$verify = ['verifybucodeuser'=>'onverify'];
foreach (['UPDATE OF affiliates ON user', 'UPDATE OF affiliatescount ON user', 'INSERT ON reagent_report'] as $fault) {
    setupStart();
    update('user','verify',0,'id','1');
    $pdo->exec("CREATE TRIGGER reject_write BEFORE $fault BEGIN SELECT RAISE(IGNORE); END");
    try {
        mirzaRegisterReferral('1','2',$verify,'test');
        throw new LogicException('Storage failure did not propagate');
    } catch (RuntimeException $error) {
        checkStart(!$pdo->inTransaction() && !account()['affiliates'] && !account()['verify'] && !account()['cardpayment']
            && !account('2')['affiliatescount'] && !$pdo->query("SELECT COUNT(*) FROM reagent_report")->fetchColumn(), "Rollback $fault");
    }
}
setupStart();
update('user','verify',0,'id','1');
dispatchStart('/start 2', $verify);
checkStart(account()['verify'] === 1 && account()['cardpayment'] === 1 && count($messages) === 3
    && $messages[0][1] === $textbotlang['users']['account']['verified'], 'New referral verification committed');
checkStart($pdo->query('SELECT get_gift,reagent FROM reagent_report')->fetchAll(PDO::FETCH_NUM) === [[0,'2']], 'New membership gift pending');
checkStart(mirzaRegisterReferral('1','3',$verify,'test') === null && account()['affiliates'] === 2, 'Locked check rejects second assignment');
checkStart(mirzaRegisterReferral('3','2',[],'test') !== null && account('2')['affiliatescount'] === 2, 'Increment does not overwrite count');
setupStart();
$interrupt = true;
try {
    dispatchStart('/start 2');
    throw new LogicException('Missed interruption');
} catch (RuntimeException $error) {
    checkStart($error->getMessage() === 'Delivery interrupted' && !$pdo->inTransaction() && account()['affiliates'] === 2
        && account('2')['affiliatescount'] === 1 && $pdo->query("SELECT COUNT(*) FROM reagent_report")->fetchColumn() === 1, 'Commit before Telegram');
}
$interrupt = false;
dispatchStart('/start 2');
checkStart($messages === $menu && account('2')['affiliatescount'] === 1, 'Replay after interrupted delivery');
setupStart();
update('user','bottype','other','id','2');
dispatchStart('/start 2');
checkStart($messages === $menu && !account()['affiliates'], 'No unrelated bot assignment');
foreach (['verify'=>0, 'roll_Status'=>0, 'joinchannel'=>'0', 'Bot_Status'=>'botstatusoff'] as $field=>$value) {
    setupStart(2);
    if ($field !== 'Bot_Status') update('user',$field,$value,'id','1');
    dispatchStart('/start 2', $field === 'Bot_Status' ? [$field=>$value] : []);
    checkStart(count($messages) === 1 && $messages !== $menu && account()['Processing_value_one'] === 'old', "Access gate $field");
}
setupStart(2);
update('user','Processing_value','{"name_panel":"panel"}','id','1');
dispatchStart('/start');
checkStart($messages === $menu && account()['Processing_value'] === '0', 'Plain start clears context');
foreach (['/start buy'=>'buy','/buy'=>'/buy','/start help'=>'help','/start usertest'=>'usertest'] as $command=>$route) {
    checkStart(dispatchStart($command) === $route && $messages === [], "Continue to $route");
}
setupStart();
dispatchStart('/start 1');
checkStart($messages[0][1] === $textbotlang['users']['affiliates']['invalidaffiliates'] && !account()['affiliates'], 'Self referral');
dispatchStart('/start 2', ['keyboardmain'=>'{"keyboard":[]}']);
checkStart($messages[0][1] === $textbotlang['users']['affiliates']['offaffiliates'] && !account()['affiliates'], 'Referrals disabled');
foreach (['fa','en','zh','ru'] as $language) {
    $textbotlang = require __DIR__ . "/../lang/$language.php";
    dispatchStart('/free');
    checkStart($messages === [['1',$textbotlang['users']['usertest']['unavailable'],'buy']], "No trial panel $language");
}
$pdo->exec("INSERT INTO marzban_panel VALUES ('ONTestAccount','test','[]')");
checkStart(dispatchStart('/free', [], 1) === '/free' && !$messages, 'Trial remains available');
update('user','step','createusertest','id','1');
dispatchStart('/free');
checkStart($messages[0][2] === 'buy' && account()['step'] === 'home', 'No visible trials releases stale test prompt');
dispatchStart('/free', ['keyboardmain'=>'{"keyboard":[]}']);
checkStart($messages[0][2] === 'menu', 'No Buy button when disabled');
echo "Start and referral: PASS ($count checks)\n";
