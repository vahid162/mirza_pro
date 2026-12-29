<?php

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../db/service_list.php';

error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
$checks = 0;
function listCheck(bool $ok, string $test): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($test);
    ++$checks;
}
function update($table, $field, $value, $where, $owner): void
{
    global $writes;
    $writes[] = [$table, $field, $value, $where, $owner];
}
function sendmessage($owner, $title, $keyboard, $mode): void
{
    global $sent;
    $sent[] = [$owner, null, $title, $keyboard];
}
function Editmessagetext($owner, $message, $title, $keyboard): void
{
    global $sent;
    $sent[] = [$owner, $message, $title, $keyboard];
}

$textbotlang = [
    'users' => [
        'sell' => ['service_sell' => 'services', 'service_not_available' => 'empty'],
        'extend' => ['selectOrderDirect' => 'renew', 'emptyServiceforExtend' => 'no renewals'],
        'page' => ['next' => 'next', 'previous' => 'previous', 'notusernameme' => 'import'],
        'search' => ['title' => 'search'], 'backbtn' => 'back',
    ],
    'keyboard' => ['backToMainMenu' => 'home'],
];
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE invoice (id_invoice TEXT PRIMARY KEY, id_user TEXT, Status TEXT, time_sell INTEGER, username TEXT, note TEXT)');
$insert = $pdo->prepare('INSERT INTO invoice VALUES (?, ?, ?, ?, ?, ?)');
$eligible = ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'];
// Ineligible rows and other customers must not affect the page count or results.
for ($i = 1; $i <= 24; $i++) {
    $insert->execute(['other' . $i, '12', 'active', 300, 'other', null]);
    $insert->execute(['old' . $i, '11', $i % 2 ? 'deleted' : 'unpaid', 300, 'old', null]);
}
for ($i = 1; $i <= 41; $i++) {
    // Identical timestamps exercise the secondary ordering across pages.
    $insert->execute([sprintf('%02d', $i), '11', $eligible[$i % 5], 100, 'item', $i % 2 ? 'memo' : null]);
}

function exerciseList(bool $renewal, int $count, string $action, int $current, int $expected, bool $import = false, bool $notes = false): void
{
    global $writes, $sent;
    $sent = $writes = [];
    $suffix = $renewal ? '_extends' : '';
    $callback = in_array($action, ['next_page', 'previous_page'], true) ? $action . $suffix : $action;
    mirzaServiceList('11', 23, $callback, $current, $renewal, $notes, $import);
    listCheck($writes === ($current === $expected ? [] : [['user', 'pagenumber', $expected, 'id', '11']]), 'only change page if needed');
    listCheck(count($sent) === 1, 'one response');
    [$owner, $editId, $title, $keyboard] = $sent[0];
    $edit = in_array($action, ['backorder', 'next_page', 'previous_page'], true);
    listCheck($owner === '11' && $editId === ($edit ? 23 : null), 'correct reply or edit');
    $heading = $renewal ? ($count ? 'renew' : 'no renewals') : ($count ? 'services' : 'empty');
    listCheck($title === $heading, 'empty and populated titles');
    $rows = json_decode($keyboard, true, 512, JSON_THROW_ON_ERROR)['inline_keyboard'];
    $buttons = array_merge(...$rows);
    $expectedKeys = [];
    for ($i = $count - ($expected - 1) * 20; $i > max(0, $count - $expected * 20); $i--) {
        $expectedKeys[] = ($renewal ? 'extend_' : 'product_') . sprintf('%02d', $i);
    }
    if ($import && !$renewal) $expectedKeys[] = 'notusernameme';
    if ($expected * 20 < $count) $expectedKeys[] = 'next_page' . $suffix;
    if ($expected > 1) $expectedKeys[] = 'previous_page' . $suffix;
    if ($count && !$renewal) $expectedKeys[] = 'searchservice';
    $expectedKeys[] = 'backuser';
    listCheck(array_column($buttons, 'callback_data') === $expectedKeys, 'eligible rows, bounded navigation, and menu actions');
    if ($count) {
        $first = $notes && $count % 2 ? '✨item | memo✨' : '✨item✨';
        listCheck($buttons[0]['text'] === $first, 'optional notes');
    }
}

foreach ([41, 21, 20, 1, 0] as $count) {
    $pdo->prepare("DELETE FROM invoice WHERE id_user='11' AND time_sell=100 AND CAST(id_invoice AS INTEGER)>?")->execute([$count]);
    $pdo->exec('PRAGMA query_only=ON');
    foreach ([false, true] as $renewal) {
        exerciseList($renewal, $count, '', 3, 1);
        exerciseList($renewal, $count, $renewal ? 'extendbtn' : 'backorder', 1, 1, true, true);
        exerciseList($renewal, $count, 'next_page', 1, $count > 20 ? 2 : 1);
        exerciseList($renewal, $count, 'previous_page', 2, 1);
        exerciseList($renewal, $count, 'next_page', 90, 1);
        if ($count === 41) {
            exerciseList($renewal, 41, 'next_page', 2, 3);
            exerciseList($renewal, 41, 'previous_page', 3, 2, false, true);
        }
    }
    $pdo->exec('PRAGMA query_only=OFF');
}
echo "Service lists: PASS ($checks checks)\n";
