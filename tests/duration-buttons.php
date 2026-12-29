<?php
// Run the actual menu builders without opening a bot connection or loading config.php.
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
$count = 0;
function checkMenu(bool $condition, string $reason): void
{
    global $count;
    if (!$condition) throw new RuntimeException($reason);
    ++$count;
}
function config_get($scope, $key) { return 'onshowprice'; }
function buttons(string $json): array
{
    $rows = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['inline_keyboard'];
    $labels = [];
    foreach ($rows as [$button]) {
        $labels[$button['callback_data']] = $button['text'];
    }
    checkMenu(count($rows) === count($labels), 'Duplicate callback');
    return $labels;
}
$source = file_get_contents(dirname(__DIR__) . '/keyboard.php');
$start = strpos($source, 'function productHiddenOnPanel(');
$end = strpos($source, '$Startelegram =', $start);
if (!$start || !$end) throw new RuntimeException('Missing keyboard functions');
eval(substr($source, $start, $end - $start));

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE invoice (Status TEXT, id_user TEXT)');
$pdo->exec('CREATE TABLE product (Service_time TEXT, hide_panel TEXT, Location TEXT, agent TEXT,
    one_buy_status TEXT, code_product TEXT, name_product TEXT, price_product TEXT, status_product TEXT)');
$add = $pdo->prepare("INSERT INTO product VALUES (?,?,?,?,?,?,'Plan','2000',?)");
function plan($days, $hidden = '{}', $panel = 'A', $agent = 'f', $first = '0', $status = 'active'): void
{
    global $add;
    $add->execute([$days, $hidden, $panel, $agent, $first, 'p' . $days, $status]);
}
$from_id = 1;
foreach (['fa', 'en', 'ru', 'zh'] as $language) {
    $textbotlang = require dirname(__DIR__) . "/lang/$language.php";
    $pdo->exec('DELETE FROM product');
    $pdo->exec('DELETE FROM invoice');
    foreach ([365, 60, 30, 7, 1, 180, 90, 120, 0] as $days) plan($days);
    plan(30, '[]', '/all');
    plan(31, '["A"]', '/all');
    plan(61, '{"2":"A"}');
    plan(91, '[]', 'B');
    plan(121, '[]', 'A', 'n');
    $buy = buttons(keyboardTimeCategory('A', 'f', 'productmonth_', 'back', true));
    $expected = [];
    foreach ([1=>'1day', 7=>'7day', 30=>1, 60=>2, 90=>3, 120=>4, 180=>6, 365=>365, 0=>'byVolume'] as $days=>$key) {
        $expected['productmonth_' . $days] = $textbotlang['common']['duration'][$key];
    }
    $expected['customsellvolume'] = $textbotlang['users']['customSellVolume']['title'];
    $expected['back'] = $textbotlang['users']['status']['backinfo'];
    checkMenu($buy === $expected, 'Standard order, labels, visibility, custom and back');

    plan(31, null);
    plan(61, '["B"]');
    plan(91, 'invalid');
    plan(121, 'true');
    plan(181, 'null');
    plan(45, '[]', '/all');
    foreach ([null, '', '-5', '7.5', 'abc', str_repeat('5', 65)] as $invalid) plan($invalid);
    $buy = buttons(keyboardTimeCategory('A', 'f', 'productmonth_'));
    checkMenu(count($buy) === 16, 'Only valid durations and back');
    foreach ([31, 30, 61, 60, 91, 90, 121, 120, 181, 180, 45] as $days) {
        checkMenu($buy["productmonth_$days"] === "⏳ $days " . trim($textbotlang['users']['status']['day']), 'Exact day count');
    }

    $pdo->exec('DELETE FROM product');
    plan(30, '["A"]', '/all');
    plan(31, '[]', 'A', 'f', '1');
    plan(42, '{');
    plan(60, '"A"');
    plan(90, null, 'A', 'f', '0', 'disable');
    $pdo->exec("INSERT INTO invoice VALUES ('Unpaid', '1'), ('active', '2')");
    $new = buttons(keyboardTimeCategory('A', 'f', 'productmonth_'));
    checkMenu(isset($new['productmonth_31']) && !isset($new['productmonth_30']), 'New buyer sees first-only plan');
    $renew = buttons(keyboardTimeCategory('A', 'f', 'productextendmonths_', 'product_id', false, true));
    checkMenu(array_keys($renew) === ['productextendmonths_60', 'productextendmonths_90', 'productextendmonths_42', 'exntedagei', 'product_id'], 'Renewals skip first-only and hidden plans');
    $pdo->exec("INSERT INTO invoice VALUES ('active', '1')");
    $returning = buttons(keyboardTimeCategory('A', 'f', 'productmonth_'));
    checkMenu(!isset($returning['productmonth_31']), 'Returning buyer skips first-only plan');
    $plans = buttons(KeyboardProduct('A', 'SELECT * FROM product ORDER BY rowid', 10, 'prodcutservice_'));
    checkMenu(array_keys($plans) === ['prodcutservice_p42', 'prodcutservice_p60', 'productsoldout', 'backuser'], 'Product visibility and sold-out behavior');
    checkMenu(str_contains($plans['prodcutservice_p42'], '1,800'), 'Discount preserved');
}
echo "Duration buttons: PASS ($count checks)\n";
