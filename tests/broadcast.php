<?php
// Synthetic files and transport only. No configuration or Telegram API.
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../db/broadcast.php';
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
ini_set('error_log', '/dev/null');
$count = 0;
function check($ok, string $reason): void
{
    global $count;
    if (!$ok) throw new RuntimeException($reason);
    ++$count;
}
function splitTelegramText($text): array { return explode('|', $text); }
function campaign(int $message, string $type = 'sendmessage', string $text = 'Hello', string $pin = 'no'): array
{
    return ['id_admin' => 999, 'id_message' => $message, 'type' => $type,
        'message' => $text, 'pingmessage' => $pin, 'btnmessage' => 'start'];
}
function state(): array
{
    global $statePath;
    return json_decode(file_get_contents($statePath), true, 32, JSON_THROW_ON_ERROR);
}
function advanceClock(): void
{
    global $statePath;
    $s = state();
    $s['until'] = 0;
    file_put_contents($statePath, json_encode($s, JSON_THROW_ON_ERROR));
}
$lang = ['Admin' => ['messageBulk' => ['progress' => 'Left %s', 'done' => 'Done']],
    'keyboard' => ['start' => 'Start', 'cancelOperation' => 'Cancel']];
$root = sys_get_temp_dir() . '/mirza-broadcast-' . bin2hex(random_bytes(12));
mkdir($root, 0700);
mkdir($root . '/cronbot', 0700);
$folder = $root . '/storage/.broadcast';
$statePath = $folder . '/state.json';
$spool = new BroadcastSpool($root);
$ok = ['ok' => true, 'result' => ['message_id' => 123]];
$limited = ['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 125]];
$trace = [];
$send = static function ($method, $payload) use (&$trace, $ok) {
    $trace[] = [$method, $payload];
    return $ok;
};
try {
    $users = $root . '/cronbot/users.json';
    $info = $root . '/cronbot/info';
    $legacy = json_encode([['id' => 12], ['id' => '13'], ['id' => 12]]);
    file_put_contents($users, $legacy);
    file_put_contents($info, json_encode(campaign(1)));
    $spool->migrate();
    check(!file_exists($users) && !file_exists($info), 'Legacy metadata retired');
    check(($spool->dispatch($send, $lang, 1) === 1) && $trace[0][1]['chat_id'] === '12', 'Exact first legacy recipient');
    $list = glob($folder . '/*.ids.json')[0];
    $hash = hash_file('sha256', $list);
    check((fileperms($list) & 0777) === 0600 && (fileperms($statePath) & 0777) === 0600, 'Private files');
    file_put_contents($users, $legacy);
    file_put_contents($info, json_encode(campaign(1)));
    $reopened = new BroadcastSpool($root);
    $reopened->dispatch($send, $lang, 1);
    check($trace[1][1]['chat_id'] === '13' && hash_file('sha256', $list) === $hash, 'Re-import respects cursor and snapshot');
    $reopened->dispatch($send, $lang);
    check(count($trace) === 3 && $trace[2][0] === 'editMessageText' && !file_exists($list), 'Deduplication and completion');
    check(!$spool->enqueue(campaign(1), [13]), 'Finished callbacks do not replay');
    check($spool->enqueue(campaign(2), [20, 21]) && $spool->enqueue(campaign(3), [30, 31]), 'Concurrent campaigns');
    check(!$spool->enqueue(campaign(2), [22]), 'Active duplicate rejected');
    $trace = [];
    $spool->dispatch($send, $lang, 4);
    check(array_column(array_column($trace, 1), 'chat_id') === ['20', '30', '21', '31'], 'Round-robin fairness');
    $spool->dispatch($send, $lang);
    check($spool->enqueue(campaign(4, 'xdaynotmessage', 'First|Last', 'yes'), [41]), 'Chunked pinned message');
    $trace = [];
    $spool->dispatch($send, $lang, 1);
    check($trace[0][1]['text'] === 'First' && $trace[0][1]['reply_markup'] === null, 'First chunk');
    check($spool->dispatch(fn() => $limited, $lang) === 1 && state()['until'] >= time() + 124, 'Durable 429 delay');
    check($reopened->dispatch($send, $lang) === 0, 'Restart cannot bypass rate limit');
    advanceClock();
    $spool->dispatch($send, $lang, 1);
    check($trace[1][1]['text'] === 'Last' && !empty($trace[1][1]['reply_markup']), 'Only rejected chunk retried');
    $spool->dispatch(fn() => $limited, $lang);
    advanceClock();
    $spool->dispatch($send, $lang);
    check($trace[2][0] === 'pinChatMessage' && $trace[2][1]['message_id'] === 123, 'Pin retry never resends message');
    check($spool->enqueue(campaign(5, 'forwardmessage', '88'), [50, 51]), 'Forward queued');
    $trace = [];
    $spool->dispatch($send, $lang, 1);
    check($trace[0][0] === 'forwardMessage' && $trace[0][1]['message_id'] === '88', 'Forward preserved');
    check(!$spool->cancel(998, 5) && !$spool->cancel(999, 4) && $spool->cancel(999, 5), 'Cancel bound to initiator and campaign');
    check($spool->dispatch($send, $lang) === 0, 'No send after cancellation');
    $spool->enqueue(campaign(6, 'unpinmessage'), [60, 61]);
    $trace = [];
    $spool->dispatch(static function ($method, $payload) use ($spool, $send, $lang, &$trace, $ok) {
        $trace[] = [$method, $spool->dispatch($send, $lang), $spool->cancel(999, 6)];
        return $ok;
    }, $lang);
    check($trace === [['unpinAllChatMessages', 0, true]] && !state()['jobs'], 'Independent cancellation and worker locks');
    foreach ([null, ['ok' => false, 'error_code' => 503], ['ok' => true], new RuntimeException('fixture-secret')] as $i => $reply) {
        $spool->enqueue(campaign(10 + $i), [70, 71]);
        $spool->dispatch(static function () use ($reply) {
            if ($reply instanceof Throwable) throw $reply;
            return $reply;
        }, $lang);
        check(count(glob($folder . '/*-review-*.json')) === $i + 1, 'Uncertain delivery held');
        advanceClock();
        $trace = [];
        $spool->dispatch($send, $lang);
        check($trace[0][1]['chat_id'] === '71', 'Uncertain recipient not retried');
    }
    $spool->enqueue(campaign(20), [80, 81]);
    // Simulate process death after the persistent claim and before HTTP acknowledgement.
    $claim = new ReflectionMethod(BroadcastSpool::class, 'claim');
    $claimed = $claim->invoke($spool, $lang);
    check($claimed[2]['chat_id'] === '80', 'Pre-send reservation');
    $trace = [];
    $reopened->dispatch($send, $lang);
    check($trace[0][1]['chat_id'] === '81' && count(glob($folder . '/*-review-*.json')) === 5, 'Crash recovery without replay');
    $spool->enqueue(campaign(21), [90, 91]);
    $spool->dispatch(fn() => ['ok' => false, 'error_code' => 403, 'description' => 'blocked'], $lang, 1);
    $trace = [];
    $spool->dispatch($send, $lang);
    check($trace[0][1]['chat_id'] === '91', 'Blocked recipient does not block the rest');
    $spool->enqueue(campaign(22), range(1000, 1100));
    check($spool->dispatch($send, $lang, 1000) === 20, 'Per-run operation cap');
    check($spool->dispatch($send, $lang, 20, 0) === 0, 'Time budget');
    $spool->cancel(999, 22);
    file_put_contents($users, 'broken');
    file_put_contents($info, json_encode(campaign(23)));
    try {
        $spool->dispatch($send, $lang);
        check(false, 'Invalid legacy queue must fail closed');
    } catch (JsonException $error) {
        check(file_get_contents($users) === 'broken' && !state()['jobs'], 'Malformed legacy data retained');
    }
    foreach (glob($folder . '/*.json') as $path) {
        check(!str_contains(file_get_contents($path), 'fixture-secret'), 'Never record exception text');
    }
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec("CREATE TABLE user (id INTEGER, bottype TEXT, User_Status TEXT, agent TEXT, last_message_time INTEGER);
        INSERT INTO user VALUES (1,NULL,'Active','f',0),(2,'0','Active','n',0),(3,'bot','Active','f',0),(4,NULL,'blocked','f',0);
        CREATE TABLE invoice (id_user INTEGER, bottype TEXT, Service_location TEXT);
        INSERT INTO invoice VALUES (1,NULL,'A'), (2,'other','B');
        CREATE TABLE marzban_panel (code_panel TEXT, name_panel TEXT);
        INSERT INTO marzban_panel VALUES ('code','A')");
    $filters = ['typeservice' => 'xdaynotmessage', 'agent' => 'all', 'typeusermessage' => 'customer',
                'selectpanel' => 'code', 'daynoyuse' => '2'];
    check(iterator_to_array(BroadcastSpool::audience($pdo, $filters)) === [1], 'Only matching active local customers');
    $filters['typeusermessage'] = 'nonecustomer';
    check(iterator_to_array(BroadcastSpool::audience($pdo, $filters)) === [2], 'Only matching local noncustomers');
    check(iterator_to_array(BroadcastSpool::audience($pdo, ['typeservice'=>'unpinmessage'])) === [1,2,4], 'Unpin limited to main bot');
    echo "PASS $count broadcast checks\n";
} finally {
    foreach (array_merge(glob($folder . '/*'), glob($folder . '/.*.json'), glob($root . '/cronbot/*')) as $file) {
        if (is_file($file)) unlink($file);
    }
    foreach ([$folder, $root . '/storage', $root . '/cronbot', $root] as $dir) rmdir($dir);
}
