<?php
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($level, $message, $file, $line) {
    if (error_reporting() & $level) throw new ErrorException($message, 0, $level, $file, $line);
    return false;
});
require_once __DIR__ . '/../db/webhook_health.php';
$count = 0;
function check(bool $ok, string $reason): void
{
    global $count;
    ++$count;
    if (!$ok) throw new RuntimeException($reason);
}
function telegram(...$arguments)
{
    global $requests, $reply, $nested, $domain, $path, $clock;
    $requests[] = $arguments;
    if ($nested) {
        $nested = false;
        WebhookHealth::refresh($domain, $path, $clock);
    }
    if ($reply === 'throw') throw new RuntimeException('private exception');
    return $reply;
}
function snapshot(): array
{
    global $path;
    $json = file_get_contents($path);
    check(!str_contains($json, 'private') && !str_contains($json, 'https:'), 'No URL, token or raw error');
    return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
}
$dir = sys_get_temp_dir() . '/webhook-check-' . bin2hex(random_bytes(6));
$path = $dir . '/webhook_health.json';
$requests = [];
$domain = 'private.invalid/telegram/subdir';
$clock = 1800000000;
$nested = true;
$reply = ['ok'=>true,'result'=>[
    'url'=>"https://$domain/index.php", 'pending_update_count'=>7, 'last_error_date'=>$clock-300,
    'last_error_message'=>'private error', 'ip_address'=>'private', 'secret_token'=>'private',
]];
try {
    WebhookHealth::refresh($domain, $path, $clock);
    check(count($requests) === 1 && snapshot() === ['updated_at'=>$clock,'ok'=>true,'matches'=>true,'pending'=>7,'last_error'=>$clock-300], 'Subpath and concurrent refresh');
    WebhookHealth::refresh($domain, $path, $clock+899);
    check(count($requests) === 1, 'Cached until 15 minutes');
    foreach (['', "https://$domain/index.php?secret=private", 'https://private.invalid/index.php'] as $wrong) {
        $clock += 900;
        $reply = ['ok'=>true, 'result'=>['url'=>$wrong,'pending_update_count'=>0]];
        WebhookHealth::refresh($domain, $path, $clock);
        check(snapshot() === ['updated_at'=>$clock,'ok'=>true,'matches'=>false,'pending'=>0,'last_error'=>0], 'Webhook mismatch');
    }
    foreach (['throw', null, ['ok'=>false,'description'=>'private'], ['ok'=>true,'result'=>[]],
        ['ok'=>true,'result'=>['url'=>'private','pending_update_count'=>-1]],
        ['ok'=>true,'result'=>['url'=>'private','pending_update_count'=>0,'last_error_date'=>'private']]] as $reply) {
        $before = count($requests);
        $clock += 900;
        WebhookHealth::refresh($domain, $path, $clock);
        WebhookHealth::refresh($domain, $path, $clock+30);
        check(snapshot() === ['updated_at'=>$clock,'ok'=>false,'matches'=>false,'pending'=>0,'last_error'=>0]
            && count($requests) === $before + 1, 'Failed attempts are cached safely');
    }
    foreach ($requests as $call) {
        check($call === ['getWebhookInfo', [], null, false], 'Only read webhook state');
    }
    $job = file_get_contents(__DIR__ . '/../cronbot/on_hold.php');
    check(substr_count($job, 'WebhookHealth::refresh(') === 1, 'Use existing scheduled job');
} finally {
    foreach (glob($dir . '/*') as $file) unlink($file);
    if (is_dir($dir)) rmdir($dir);
}
echo "webhook-health: PASS ($count checks)\n";
