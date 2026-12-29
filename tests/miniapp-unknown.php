<?php
// Exercise the real purchase handler with local tables. No config, Telegram or panel access.
namespace { require_once dirname(__DIR__) . '/db/checkouts.php'; function clearSelectCache(...$args) {} }
namespace MiniPurchaseTest {
use PDO, RuntimeException;
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new \ErrorException($message, 0, $level, $file, $line);
});
$root = dirname(__DIR__);
$source = file_get_contents($root . '/api/miniapp.php');
$start = strpos($source, 'function mini_purchase(');
$end = strpos($source, 'match ($action)', (int) $start);
if ($start === false || $end === false) throw new RuntimeException('Missing purchase handler');
// PDO binds numeric parameters as strings, and SQLite needs an explicit numeric comparison.
eval('namespace MiniPurchaseTest; use PDO, Throwable, RuntimeException; ' .
    str_replace('>= :min_balance', '>= CAST(:min_balance AS INTEGER)', substr($source, $start, $end - $start)));

function random_bytes($size) { return str_repeat('a', $size); }
function error_log($text) { $GLOBALS['logs'][] = $text; }
function sendReport($text, ...$args) {
    $GLOBALS['reports'][] = $text;
    if ($GLOBALS['case'] === 'report failure') throw new RuntimeException('private-detail');
}
function sendMessageService(...$args) { ++$GLOBALS['deliveries']; }
function usernameMethodKey($method) { return 'random'; }
function jdate($format) { return 'date'; }
function generateUsername(...$args) { return 'buyer'; }
function rowExists(...$args) { return false; }
function select($table, ...$args) {
    return match ($table) {
        'marzban_panel' => ['name_panel' => 'panel', 'status' => 'active', 'agent' => 'all', 'type' => 'Marzban',
            'limit_panel' => null, 'MethodUsername' => 'random', 'namecustom' => '', 'sublink' => 'onsublink', 'config' => 'off'],
        'product' => ['Location' => 'panel', 'agent' => 'f', 'price_product' => 30, 'code_product' => 'plan',
            'name_product' => 'plan', 'Volume_constraint' => 5, 'Service_time' => 30, 'category' => 'plans'],
        'affiliates' => ['status_commission' => 'off'],
        'user' => ['Balance' => 70],
    };
}
$textbotlang = require $root . '/lang/fa.php';
$setting = ['Channel_Report' => '', 'scorestatus' => '0'];
$usercheck = ['id' => 1, 'username' => 'private-detail', 'agent' => 'f', 'pricediscount' => 0,
    'namecustom' => '', 'affiliates' => null, 'Balance' => 100, 'number' => 'none'];
$ManagePanel = new class {
    function DataUser(...$args) { return []; }
    function createUser(...$args) {
        global $pdo, $case, $calls, $reserved;
        ++$calls;
        $reserved = !$pdo->inTransaction() && $pdo->query("SELECT Status FROM invoice WHERE id_user=1")->fetchColumn() === 'review'
            && (int) $pdo->query('SELECT Balance FROM user')->fetchColumn() === 70;
        $ok = ['status' => 'successful', 'username' => 'buyer', 'subscription_url' => 'https://example.invalid/sub'];
        $no = ['status' => 'Unsuccessful', 'msg' => 'private-detail'];
        return match ($case) {
            'success', 'activation failure' => $ok,
            'rejected', 'refund failure' => $no,
            'timeout' => throw new RuntimeException('private-detail'),
            'contradictory' => $ok + ['outcome_unknown' => true],
            'mismatch' => ['username' => 'other'] + $ok,
            'malformed' => null,
            'incomplete' => ['status' => 'successful'],
            default => $no + ['outcome_unknown' => true],
        };
    }
};
$cases = ['unknown', 'contradictory', 'timeout', 'malformed', 'mismatch', 'incomplete', 'report failure',
    'refund failure', 'activation failure', 'rejected', 'collision', 'insufficient', 'success'];
foreach ($cases as $case) {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE user(id INTEGER, Balance INTEGER); INSERT INTO user VALUES (1,100);
        CREATE TABLE invoice(id_user INTEGER,id_invoice TEXT PRIMARY KEY,username,time_sell,Service_location,
        name_product,price_product,Volume,Service_time,Status,note,refral,notifctions)');
    if ($case === 'insufficient') $pdo->exec('UPDATE user SET Balance=10');
    if ($case === 'collision') $pdo->exec("INSERT INTO invoice(id_user,id_invoice,Status) VALUES (2,'61616161','active')");
    if ($case === 'refund failure') $pdo->exec("CREATE TRIGGER fail BEFORE UPDATE ON user WHEN NEW.Balance>OLD.Balance
        BEGIN SELECT RAISE(ABORT,'private-detail'); END");
    if ($case === 'activation failure') $pdo->exec("CREATE TRIGGER fail BEFORE UPDATE ON invoice
        BEGIN SELECT RAISE(ABORT,'private-detail'); END");
    $calls = $deliveries = 0;
    $reserved = false;
    $logs = $reports = [];
    http_response_code(200);
    ob_start();
    mini_purchase(['country_id' => 'p', 'service_id' => 'plan'], 'POST');
    $body = ob_get_clean();
    $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    $status = $pdo->query('SELECT Status FROM invoice WHERE id_user=1')->fetchColumn();
    $balance = (int) $pdo->query('SELECT Balance FROM user')->fetchColumn();
    $early = in_array($case, ['collision', 'insufficient'], true);
    $success = $case === 'success';
    $review = !$success && !$early && $case !== 'rejected';
    if ($pdo->inTransaction() || $calls !== (int) !$early || $reserved === $early || $deliveries !== (int) $success
        || $status !== ($review ? 'review' : ($success ? 'active' : false))
        || $balance !== ($case === 'insufficient' ? 10 : ($review || $success ? 70 : 100))
        || http_response_code() !== ($success ? 200 : ($review ? 409 : 500))
        || ($success ? ($response['service']['status'] ?? '') !== 'active' : ($response['status'] ?? null) !== false)
        || ($review && $reports !== ['Mini App purchase needs review'])
        || ($case === 'collision' && $pdo->query('SELECT Status FROM invoice WHERE id_user=2')->fetchColumn() !== 'active')
        || str_contains($body . implode($reports) . implode($logs), 'private-detail')) {
        throw new RuntimeException("Unexpected Mini App purchase outcome: $case");
    }
}
echo 'Mini App purchase cases passed: ' . count($cases) . PHP_EOL;
}
