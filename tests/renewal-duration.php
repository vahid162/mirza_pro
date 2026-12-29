<?php

if (PHP_SAPI !== 'cli') exit(1);
define('MIRZA_RENEWAL_INCLUDE_ONLY', true);
require_once __DIR__ . '/renewal-confirmation.php';

error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
$checks = 0;
function durationCheck(bool $ok, string $test): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($test);
    ++$checks;
}
function savedata(...$args): void { $GLOBALS['renewalTrace']['mutations'][] = ['savedata', $args]; }
function config_get(...$args): string { return 'offshowprice'; }
function KeyboardCategory(...$args): string { return json_encode($args); }

eval(renewalSourceFunction(file_get_contents(__DIR__ . '/../function.php'), 'invoiceBelongsToUser'));
eval(renewalSourceFunction(file_get_contents(__DIR__ . '/../keyboard.php'), 'productHiddenOnPanel'));
$source = file_get_contents(__DIR__ . '/../index.php');
$begin = strpos($source, "} elseif (preg_match('/productextendmonths_");
$end = strpos($source, '} elseif ($datain == "discountextend")');
durationCheck($begin !== false && $end > $begin, 'renewal menu branches exist');
$code = 'if (false) {' . substr($source, $begin, $end - $begin) . '}';
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE product (id INTEGER, display_order INTEGER, Location TEXT, agent TEXT, code_product TEXT, one_buy_status TEXT, price_product REAL, name_product TEXT, Service_time INTEGER, Volume_constraint INTEGER, note TEXT)');
$pdo->exec("INSERT INTO product VALUES (1, 0, 'panel-a', 'f', 'option', '0', 100, 'standard-plan', 30, 5, ''), (2, 0, 'panel-a', 'f', 'different', '0', 200, 'long-plan', 60, 10, '')");
$pdo->exec('CREATE TABLE service_other (username TEXT, type TEXT, status TEXT, time INTEGER, value TEXT)');
// SQLite can report the prior DML row count for a SELECT. Set up an empty
// history so the current-plan branch sees zero prior paid renewals.
$pdo->exec('DELETE FROM service_other');
$pdo->exec('PRAGMA query_only=ON');

function runDuration(string $datain, $state, array $fixtures = [], bool $category = false): array
{
    global $code, $pdo, $renewalContext, $renewalTrace;
    $renewalTrace = ['mutations' => [], 'reads' => [], 'edits' => [], 'messages' => []];
    $renewalContext = $fixtures + renewalTestDefaults();
    $from_id = $renewalContext['from_id'];
    $user = ['step' => 'home', 'Processing_value' => $state, 'agent' => 'f', 'pricediscount' => '0', 'Balance' => '200'];
    $setting = ['statuscategorygenral' => $category ? 'oncategorys' : 'offcategorys'];
    $message_id = 1;
    $keyboard = 'HOME';
    $textbotlang = $renewalContext['textbotlang'];
    $textbotlang['users']['extend'] += ['selectservice' => 'Select', 'confirm' => 'Confirm', 'discount' => 'Discount', 'invoiceCreated' => '%s %s %s'];
    $textbotlang['users']['backbtn'] = 'Back';
    $textbotlang['keyboard']['backToServiceInfo'] = 'Back';
    eval($code);
    return $renewalTrace;
}

$defaults = renewalTestDefaults();
$valid = '{"id_invoice":"invoice-1"}';
foreach (['productextendmonths_30', 'serviceextendselect_option', 'exntedagei'] as $callback) {
    foreach ([null, '0', 'null', '[]', '{}', 'bad', 0, [], '{"id_invoice":[]}', '{"id_invoice":true}', '{"id_invoice":" "}'] as $state) {
        $result = runDuration($callback, $state, [], true);
        durationCheck($result['reads'] === [] && !$result['mutations'] && !$result['edits'], 'cleared state must stop immediately');
        durationCheck($result['messages'] === [['example-user', 'Restart extension selection', 'HOME', 'HTML']], 'stale buttons return to menu');
    }
    foreach ([
        ['invoice' => false],
        ['invoice' => ['id_user' => 'someone-else'] + $defaults['invoice']],
        ['invoice' => ['Service_location' => ''] + $defaults['invoice']],
        ['panel' => false],
        ['panel' => ['status_extend' => 'off_extend'] + $defaults['panel']],
    ] as $fixture) {
        $result = runDuration($callback, $valid, $fixture);
        durationCheck(!$result['mutations'] && !$result['edits'] && count($result['messages']) === 1, 'stale or disabled service is rejected');
        durationCheck(count($result['reads']) === (isset($fixture['invoice']) ? 1 : 2), 'avoid unnecessary panel reads');
    }
}
$result = runDuration('productextendmonths_30', $valid);
$rows = json_decode($result['edits'][0][3], true, 512, JSON_THROW_ON_ERROR)['inline_keyboard'];
durationCheck(array_column(array_merge(...$rows), 'callback_data') === ['serviceextendselect_option', 'product_invoice-1'], 'only matching plans plus back button');
durationCheck(!$result['messages'] && !$result['mutations'], 'duration is read-only without categories');
$result = runDuration('productextendmonths_30', $valid, [], true);
durationCheck($result['mutations'] === [['savedata', ['save', 'extmonth', '30']]], 'category duration saved');
durationCheck(json_decode($result['edits'][0][3], true) === ['panel-a', 'f', 'product_invoice-1', 'extcategorynames_'], 'category menu unchanged');
$result = runDuration('serviceextendselect_option', $valid);
durationCheck(count($result['mutations']) === 4 && $result['mutations'][3] === ['savedata', ['save', 'code_product', 'option']], 'quotation settings preserved');
durationCheck($result['edits'][0][2] === 'example-service standard-plan 100', 'matching plan quoted');
$resolve = static function ($table, $field, $key, $value) use ($defaults) {
    $row = match ($table) {
        'invoice' => $defaults['invoice'],
        'marzban_panel' => $defaults['panel'],
        'product' => ['name_product' => 'standard-plan', 'code_product' => 'option'],
    };
    return $row[$key] === $value ? $row : false;
};
$result = runDuration('exntedagei', $valid, ['selectResolver' => $resolve]);
durationCheck($result['edits'][0][2] === 'example-service standard-plan 100', 'current plan quotation preserved');
echo "Renewal durations: PASS ($checks checks)\n";
