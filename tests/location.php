<?php
// Execute production handlers against local tables and a deterministic panel. Never load config.php.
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
$textbotlang = require $root . '/lang/fa.php';
$source = file_get_contents($root . '/panels.php');
eval(substr($source, strpos($source, 'class ManagePanel')));
$source = file_get_contents($root . '/function.php');
eval(segment($source, 'function invoiceBelongsToUser(', 'function decodeRenewalConfirmation('));
// PDO binds positional parameters as text. SQLite needs an explicit numeric comparison.
eval(segment($source, 'function deductBalance(', 'function addBalance('));
$index = file_get_contents($root . '/index.php');
$handlers = 'if (false) {' . segment($index, "} elseif (preg_match('/changelink_", "} elseif (preg_match('/Extra_volume_")
    . segment($index, "} elseif (preg_match('/^changeloc_", "} elseif (preg_match('/disorder-") . '}';
function clearSelectCache($table) {}
function select($table, $fields, $where, $value, ...$args)
{
    global $pdo, $panels;
    if ($table === 'marzban_panel') {
        foreach ($panels as $panel) if ($panel[$where] === $value) return $panel;
        return false;
    }
    $stmt = $pdo->prepare("SELECT $fields FROM $table WHERE $where = ?");
    $stmt->execute([$value]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}
function update($table, $field, $value, $where, $id): void
{
    global $pdo;
    $pdo->prepare("UPDATE $table SET $field=? WHERE $where=?")->execute([$value, $id]);
}
function sendmessage(...$args) { $GLOBALS['messages'][] = $args[1]; }
function Editmessagetext(...$args) { $GLOBALS['edits'][] = $args; }
function sendWireguardFiles(...$args) {}
function formatBytes($bytes) { return (string) $bytes; }
function jdate(...$args) { return 'date'; }
function telegram($method, $args) { $GLOBALS['reports'][] = $args['text']; }
function config_get(...$args) { return 'ondirectbuy'; }
function step(...$args) {}

class FakePanel extends ManagePanel
{
    public array $events = [];
    public array $account;
    public array $sourceChanges = [];
    public mixed $created = ['status'=>'successful', 'username'=>'sample', 'subscription_url'=>'https://target.invalid/sub/test', 'configs'=>[]];
    public mixed $verify = [];
    public bool $cleanup = true;
    public bool $changeInvoice = false;
    public bool $throwOnCreate = false;
    public array $duringCreate;
    public array $duringCleanup;
    public function __construct()
    {
        $this->account = ['status'=>'active', 'username'=>'sample', 'expire'=>time()+86400,
            'data_limit'=>1000, 'used_traffic'=>200, 'data_limit_reset'=>'no_reset'];
    }
    function createUser($name_panel, $code_product, $usernameC, array $Data_Config)
    {
        global $pdo;
        $this->events[] = 'create:' . $name_panel;
        $this->duringCreate = [$pdo->inTransaction(), history()['status'], invoice()['Service_location'], $Data_Config];
        if ($this->changeInvoice) $pdo->exec("UPDATE invoice SET Status='cancelled' WHERE id_invoice='order'");
        if ($this->throwOnCreate) throw new RuntimeException('private');
        return $this->created;
    }
    function DataUser($name_panel, $username)
    {
        $this->events[] = 'read:' . $name_panel;
        if ($name_panel === 'old') return isset($this->duringCreate) ? $this->sourceChanges + $this->account : $this->account;
        if (!is_array($this->verify)) return $this->verify;
        return $this->verify + ['used_traffic'=>0,'data_limit'=>$this->account['data_limit'] ? 800 : 0] + $this->account;
    }
    function RemoveUser($name_panel, $username)
    {
        global $pdo;
        $this->events[] = 'remove:' . $name_panel;
        $this->duringCleanup = [$pdo->inTransaction(), history()['status'], history()['output'], invoice()['Service_location']];
        return $this->cleanup ? ['status'=>'successful'] : ['status'=>'Unsuccessful','msg'=>'private'];
    }
    function Revoke_sub($name_panel, $username)
    {
        $this->events[] = 'revoke';
        return $this->created;
    }
}
function setupFixture(): void
{
    global $pdo, $ManagePanel, $setting, $panels, $messages, $edits, $reports;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE user (id TEXT PRIMARY KEY, Balance INTEGER, agent TEXT, maxbuyagent INT,
        limitchangeloc TEXT, Processing_value TEXT, Processing_value_one TEXT, pricediscount INT)");
    $pdo->exec("INSERT INTO user VALUES ('7',100,'f',0,'','0','0',20)");
    $pdo->exec('CREATE TABLE invoice (id_invoice TEXT PRIMARY KEY, id_user TEXT, username TEXT, Service_location TEXT, Status TEXT)');
    $pdo->exec("INSERT INTO invoice VALUES ('order','7','sample','old','active'), ('other','8','sample','else','active')");
    $pdo->exec('CREATE TABLE service_other (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user TEXT, username TEXT,
        value TEXT, type TEXT, time TEXT, price INTEGER, status TEXT NOT NULL, output TEXT NOT NULL)');
    $ManagePanel = new FakePanel();
    $messages = $edits = $reports = [];
    $setting = ['statuslimitchangeloc'=>1, 'limitnumber'=>'{"free":0,"all":2}', 'Channel_Report'=>'admin'];
    $attributes = ['status'=>'active', 'changeloc'=>'onchangeloc', 'agent'=>'all', 'hide_user'=>null,
        'type'=>'marzban', 'config'=>'offconfig', 'sublink'=>'onsublink', 'limit_panel'=>'unlimited','priceChangeloc'=>50];
    $panels = [
        ['name_panel'=>'old', 'code_panel'=>'a', 'url_panel'=>'https://old.invalid'] + $attributes,
        ['name_panel'=>'new', 'code_panel'=>'b', 'url_panel'=>'https://new.invalid', 'inboundid'=>'5'] + $attributes,
    ];
}
function wallet() { return select('user', '*', 'id', '7'); }
function invoice() { return select('invoice', '*', 'id_invoice', 'order'); }
function history() { return $GLOBALS['pdo']->query('SELECT * FROM service_other')->fetch(PDO::FETCH_ASSOC); }
function callback(string $datain, ?array $staleUser = null): void
{
    global $handlers, $pdo, $textbotlang, $ManagePanel, $setting;
    $user = $staleUser ?? wallet();
    $from_id = '7';
    $first_name = $username = 'demo';
    $message_id = 111;
    $keyboard = $list_marzban_panel_userschange = $step_payment = 'keyboard';
    $errorreport = $otherservice = 1;
    eval($handlers);
}
function startTransfer(): string
{
    global $edits;
    callback('changeloc_order');
    callback('changelocselectlo-b');
    $button = json_decode(end($edits)[3], true)['inline_keyboard'][0][0]['callback_data'] ?? '';
    check(str_starts_with($button, 'confirmchangeloccha_') && strlen($button) <= 64, 'One-time confirmation');
    return $button;
}
function unchanged(string $label): void
{
    global $ManagePanel, $pdo;
    check(wallet()['Balance'] === 100 && !wallet()['limitchangeloc'] && invoice()['Service_location'] === 'old'
        && !in_array('remove:old', $ManagePanel->events) && !$pdo->inTransaction(), $label);
}
setupFixture();
$confirm = startTransfer();
$oldUser = wallet();
check(json_decode($oldUser['Processing_value_one'], true)['fee'] === 40, 'Discounted quote');
callback($confirm);
check($ManagePanel->events === ['read:old','read:old','create:new','read:new','read:old','remove:old'], 'Verify both panels before remove');
check(array_slice($ManagePanel->duringCreate, 0, 3) === [false, 'pending','old'], 'Durable reservation before external creation');
$data = $ManagePanel->duringCreate[3];
check($data['type'] === 'location_transfer' && $data['data_limit'] === 800 && $data['expire'] === $ManagePanel->account['expire'], 'Keep remaining quota and deadline');
check($ManagePanel->duringCleanup === [false, 'paid','source_cleanup_pending','new'], 'Only remove after commit');
check(history()['output'] === '' && history()['price'] === 40 && wallet()['Balance'] === 60 && wallet()['limitchangeloc'] === '1', 'Charge once');
check(select('invoice', '*', 'id_invoice', 'other')['Service_location'] === 'else', 'No other invoice changed');
callback($confirm);
callback($confirm, $oldUser);
check(wallet()['Balance'] === 60 && count($ManagePanel->events) === 6, 'Callback replay');

foreach (['free','legacy','unlimited','credit'] as $mode) {
    setupFixture();
    $pdo->exec("ALTER TABLE invoice ADD COLUMN inboundid TEXT");
    if ($mode === 'legacy') $panels[1]['priceChangeloc'] = null;
    if ($mode === 'free') $setting['limitnumber'] = '{"free":1,"all":1}';
    if ($mode === 'unlimited') {
        $ManagePanel->account = ['data_limit'=>null, 'expire'=>0, 'data_limit_reset'=>null] + $ManagePanel->account;
        $ManagePanel->sourceChanges = ['data_limit'=>0, 'expire'=>null, 'used_traffic'=>201];
    }
    if ($mode === 'credit') $pdo->exec("UPDATE user SET agent='n2', Balance=0, maxbuyagent=40");
    callback(startTransfer());
    $balance = match ($mode) { 'credit'=>-40, 'unlimited'=>60, default=>100 };
    check(wallet()['Balance'] === $balance && invoice()['Service_location'] === 'new' && invoice()['inboundid'] === '5', $mode);
}
foreach ([['url_panel'=>'https://OLD.invalid:443/'],['status'=>'inactive'],['agent'=>'n2'],['hide_user'=>'[7]'],
    ['changeloc'=>'offchangeloc'], ['priceChangeloc'=>-10], ['limit_panel'=>0], ['url_panel'=>''], ['type'=>'WGDashboard'], null] as $change) {
    setupFixture();
    callback('changeloc_order');
    if ($change === null) unset($panels[1]);
    else $panels[1] = $change + $panels[1];
    callback('changelocselectlo-b');
    check(!history() && count($edits) === 1 && count($messages) === 1, 'Unavailable target rejected before charge');
}
foreach (['owner','fee','target','limit','old-button','spent','expired','identity','malformed','stale',
    'recurring','unknown-reset','unverifiable-target'] as $failure) {
    setupFixture();
    if ($failure === 'unverifiable-target') $panels[1]['type'] = 'marzneshin';
    $confirm = startTransfer();
    $stale = null;
    switch ($failure) {
        case 'owner': $pdo->exec("UPDATE invoice SET id_user='8'"); break;
        case 'fee': $panels[1]['priceChangeloc'] = 250; break;
        case 'target': $panels[1]['url_panel'] = 'https://changed.invalid'; break;
        case 'limit': $setting['limitnumber'] = '{"all":0,"free":0}'; break;
        case 'old-button': $confirm = 'confirmchangeloccha_order'; break;
        case 'spent': $ManagePanel->account['used_traffic'] = 1000; break;
        case 'recurring': $ManagePanel->account['data_limit_reset'] = 'month'; break;
        case 'unknown-reset': unset($ManagePanel->account['data_limit_reset']); break;
        case 'expired': $ManagePanel->account['expire'] = time()-1; break;
        case 'identity': $ManagePanel->account['username'] = 'another'; break;
        case 'malformed': unset($ManagePanel->account['expire']); break;
        case 'stale': $stale = wallet(); $pdo->exec("UPDATE user SET Processing_value_one='0'"); break;
    }
    callback($confirm, $stale);
    unchanged($failure);
    check(!history() && !in_array('create:new', $ManagePanel->events), $failure);
}
foreach (['failed','unknown','throw','missing','malformed','wrong','read','quota','deadline','invoice',
    'used','reset','missing-reset','source-read','source-renewal','source-quota','source-reset','source-usage'] as $mode) {
    setupFixture();
    $confirm = startTransfer();
    switch ($mode) {
        case 'failed': case 'unknown': $ManagePanel->created = ['status'=>'Unsuccessful','msg'=>'private','outcome_unknown'=>$mode === 'unknown']; break;
        case 'throw': $ManagePanel->throwOnCreate = true; break;
        case 'missing': $ManagePanel->created = null; break;
        case 'malformed': $ManagePanel->created['subscription_url'] = []; break;
        case 'wrong': $ManagePanel->created['username'] = 'another'; break;
        case 'read': $ManagePanel->verify = null; break;
        case 'quota': $ManagePanel->verify = ['data_limit'=>0]; break;
        case 'used': $ManagePanel->verify = ['used_traffic'=>1]; break;
        case 'reset': $ManagePanel->verify = ['data_limit_reset'=>'day']; break;
        case 'missing-reset': $ManagePanel->verify = ['data_limit_reset'=>null]; break;
        case 'source-read': $ManagePanel->sourceChanges = ['status'=>'Unsuccessful']; break;
        case 'source-renewal': $ManagePanel->sourceChanges = ['expire'=>$ManagePanel->account['expire'] + 86400]; break;
        case 'source-quota': $ManagePanel->sourceChanges = ['data_limit'=>2000]; break;
        case 'source-reset': $ManagePanel->sourceChanges = ['data_limit_reset'=>'week']; break;
        case 'source-usage': $ManagePanel->sourceChanges = ['used_traffic'=>201]; break;
        case 'deadline': $ManagePanel->verify = ['expire'=>0]; break;
        case 'invoice': $ManagePanel->changeInvoice = true; break;
    }
    callback($confirm);
    callback($confirm);
    unchanged($mode);
    check(history()['status'] === 'failed' && history()['price'] === 0 && history()['output'] === ($mode === 'failed' ? 'create_failed':'destination_review'), 'Failure record');
    check(!str_contains(json_encode([$messages,$reports,history()]), 'private'), 'No raw response');
    if ($mode === 'unknown') {
        callback(startTransfer());
        check(count(array_keys($ManagePanel->events, 'create:new')) === 1, 'No blind retry');
    }
}
setupFixture();
$ManagePanel->cleanup = false;
callback(startTransfer());
check(invoice()['Service_location'] === 'new' && wallet()['Balance'] === 60 && history()['output'] === 'source_cleanup_pending', 'Deferred cleanup');
setupFixture();
$pdo->exec("CREATE TRIGGER reject_insert BEFORE INSERT ON service_other BEGIN SELECT RAISE(FAIL, 'test'); END");
callback(startTransfer());
unchanged('Reservation rollback');
check(!in_array('create:new', $ManagePanel->events), 'No create after reservation failure');
foreach ([null, ['status'=>'Unsuccessful'], ['status'=>'successful','outcome_unknown'=>true], ['status'=>'successful','subscription_url'=>[]]] as $bad) {
    setupFixture();
    $ManagePanel->created = $bad;
    callback('confirmchange_order');
    check(!$edits && !$reports && $messages === [$textbotlang['users']['changeLink']['error']], 'Failed revoke never claims success');
}
setupFixture();
callback('confirmchange_order');
check(count($edits) === 1 && count($reports) === 1, 'Successful revoke');
$manager = new ManagePanel();
check($manager->Revoke_sub('missing','test')['status'] === 'Unsuccessful'
    && $manager->RemoveUser('missing','test')['status'] === 'Unsuccessful'
    && $manager->Modifyuser('test','missing')['status'] === false, 'Missing panel wrappers');
echo "location: PASS ($count checks)\n";
