<?php
// Load pure webhook code only. Never load a site config or call Telegram.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
set_error_handler(static function (int $severity, string $message) {
    throw new ErrorException($message, 0, $severity);
});

function check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    ++$checks;
}

function telegram($method, $data, $token = null): array
{
    global $requests, $accepted;
    $requests[] = [$method, $data, $token];
    return ['ok' => $accepted];
}

function config_get($scope, $key)
{
    return $GLOBALS['stored'];
}

$checks = 0;
$root = dirname(__DIR__);
$source = file_get_contents($root . '/function.php');
$start = strpos($source, 'function checktelegramip(');
$end = strpos($source, 'function addCronIfNotExists(');
check($start !== false && $end > $start, 'Webhook helper block missing');
eval(substr($source, $start, $end - $start));

$stored = str_repeat('a', 46) . '_-';
$header = 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN';
$_SERVER = ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '149.154.160.1'];
$_GET = ['secret' => $stored];
check(!webhookSecretMatches($stored), 'Query-only legacy credential accepted');
check(checktelegramip(), 'Known Telegram address rejected');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
check(!checktelegramip(), 'Unexpected sender accepted');
foreach ([null, false, 1, [], [$stored], '', ' ', "$stored ", "$stored\n", "$stored,$stored", str_repeat('x', 257)] as $bad) {
    $_SERVER[$header] = $bad;
    check(!webhookSecretMatches($stored), 'Malformed header accepted');
    check(!webhookSecretMatches($bad), 'Malformed or missing credentials matched');
}
$_SERVER[$header] = strtoupper($stored);
check(!webhookSecretMatches($stored), 'Invalid header fell back to old query');
$_GET = [];
$_SERVER[$header] = $stored;
check(webhookSecretMatches($stored), 'Valid header rejected');
$_SERVER['REQUEST_METHOD'] = 'GET';
check(!webhookSecretMatches($stored), 'Unexpected HTTP method accepted');
foreach (['', '[]', '{}', 'false', 'null', '{"message":{"text":"a"}}', '{"update_id":42}',
    '{"update_id":-1,"message":{"text":"a"}}', '{"update_id":"42","message":{"text":"a"}}',
    '{"update_id":42,"message":null}', '{"update_id":42,"message":"invalid"}'] as $invalid) {
    check(decodeTelegramWebhookUpdate($invalid) === null, 'Invalid webhook body accepted');
}
foreach (['message', 'callback_query', 'pre_checkout_query', 'chat_member', 'inline_query'] as $type) {
    $update = ['update_id' => 42, $type => ['from' => ['id' => 1]]];
    check(decodeTelegramWebhookUpdate(json_encode($update)) === $update, 'Valid update rejected');
}

$requests = [];
$accepted = true;
$domainhosts = 'example.invalid/subdir';
check(registerMainWebhook(), 'Main registration failed');
check($requests[0] === ['setWebhook', [
    'url' => 'https://example.invalid/subdir/index.php', 'secret_token' => $stored,
], null], 'Main registration did not use a clean URL and header credential');
$stored = 'invalid token';
check(!registerMainWebhook() && count($requests) === 1, 'Invalid key reached Telegram');
check(!setAgentWebhook('sample', 9, 'example_bot', ''), 'Agent registered with an empty key');
check(!setAgentWebhook('sample', 9, 'example?secret=', 'secret'), 'Invalid agent URL accepted');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE botsaz(id INTEGER PRIMARY KEY, webhook_secret TEXT)');
$pdo->exec("INSERT INTO botsaz VALUES (1, ''), (2, 'unchanged')");
$agent = ['id' => 1, 'id_user' => '9', 'username' => 'example_bot', 'bot_token' => 'sample'];
check(registerExistingAgentWebhook($agent), 'Legacy reseller registration failed');
$generated = $pdo->query('SELECT webhook_secret FROM botsaz WHERE id=1')->fetchColumn();
check(strlen($generated) === 48 && validWebhookSecret($generated), 'Agent credential not persisted');
check($requests[1] === ['setWebhook', [
    'url' => 'https://example.invalid/subdir/vpnbot/9example_bot/index.php', 'secret_token' => $generated,
], 'sample'], 'Agent registration payload mismatch');
check(registerExistingAgentWebhook($agent) && $requests[2] === $requests[1], 'A stale retry replaced the saved key');
check($pdo->query('SELECT webhook_secret FROM botsaz WHERE id=2')->fetchColumn() === 'unchanged', 'Other agent changed');
$accepted = false;
check(!registerExistingAgentWebhook($agent), 'Failed agent registration reported as successful');
$stored = $generated;
check(!registerMainWebhook(), 'Failed main registration reported as successful');

foreach (['index.php', 'vpnbot/Default/index.php', 'vpnbot/update/index.php'] as $path) {
    $entry = file_get_contents("$root/$path");
    $ip = strpos($entry, '!checktelegramip()');
    $auth = strpos($entry, '!webhookSecretMatches(');
    $input = strpos($entry, 'requireTelegramWebhookUpdate()');
    $load = strpos($entry, "require_once 'botapi.php'");
    check($ip !== false && $ip < $auth && $auth < $input && $input < $load, "Auth order changed in $path");
    if ($path === 'index.php') {
        check(strpos($entry, 'isDuplicateUpdate($update_id)') > $load, 'Update recorded before auth');
    }
}
check(!str_contains(file_get_contents("$root/botapi.php"), 'isDuplicateUpdate($update_id)'), 'Shared API include recorded an update');
check(str_contains(file_get_contents("$root/install/index.php"), "'secret_token' => " . '$webhookSecret'), 'Installer omitted header credential');
foreach (['function.php', 'install/index.php', 'table.php', 'install.sh'] as $path) {
    check(!str_contains(file_get_contents("$root/$path"), '?secret='), "Query credential in $path");
}
// Exercise the real entry-point guard with an already-seen update ID.
$entry = file_get_contents("$root/index.php");
$part = substr($entry, strpos($entry, '$isStarSettlement ='), strpos($entry, "require_once 'jdf.php'") - strpos($entry, '$isStarSettlement ='));
check(str_contains($part, 'isDuplicateUpdate($update_id)'), 'Missing cache guard');
$part = str_replace(['isDuplicateUpdate($update_id)', 'exit;'], ['true', 'return false;'], $part);
$passes = static function (array $webhookUpdate) use ($part): bool {
    return eval($part . 'return true;');
};
check(!$passes(['message'=>['text'=>'ordinary']]), 'Ordinary replay passed cache');
check($passes(['message'=>['successful_payment'=>['currency'=>'XTR']]]), 'Star retry skipped durable settlement');
$part = substr($entry, strpos($entry, 'if ((int) $userLock'), strpos($entry, 'if (isset($update[\'pre_checkout_query\']))') - strpos($entry, 'if ((int) $userLock'));
check(str_contains($part,'$isStarSettlement'), 'Lock timeout guard missing');
$busy = static function () use ($part) {
    $isStarSettlement = true;
    $callback_query_id = null;
    eval(str_replace('$userLock->fetchColumn()', '0', $part));
};
$busy();
check(http_response_code() === 503, 'Star lock timeout acknowledged');
http_response_code(200);
$now = file_get_contents("$root/payment/nowpayment.php");
check(str_contains($now, 'http_response_code(503)') && str_contains($now, 'http_response_code(500)'), 'Provider verification/settlement errors acknowledged');
echo "webhook-auth: PASS ($checks checks)\n";
