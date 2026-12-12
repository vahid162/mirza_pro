<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
if (!class_exists(Endroid\QrCode\Builder\Builder::class)) require __DIR__ . '/../vendor/autoload.php';
error_reporting(E_ALL);
set_error_handler(static function ($level,$message,$file,$line): bool {
    if (error_reporting() & $level) throw new ErrorException($message, 0, $level, $file, $line);
    return false;
});

function qrCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
    echo "PASS: $test\n";
}
function qrSegment(string $code, string $start, string $end): string
{
    $pos = strpos($code, $start);
    $last = $pos === false ? false : strpos($code, $end, $pos);
    if ($pos === false || $last === false) throw new RuntimeException("Missing QR section: $start");
    return substr($code, $pos, $last - $pos);
}
function telegram(string $method, array $data)
{
    global $requests, $photoResult;
    $requests[] = [$method, $data];
    return $method === 'sendphoto' ? $photoResult : ['ok'=>true];
}
function isTelegramChatIdEmpty($id): bool { return empty($id); }
function check_active_btn(...$args): bool { return true; }
function sendmessage($id, $text, ...$args): void { telegram('sendmessage',['chat_id'=>$id,'text'=>$text]); }

$source = file_get_contents(__DIR__ . '/../function.php');
$sections = qrSegment($source, 'use Endroid', '#-----------shell helper')
    . qrSegment($source, 'function createqrcode(', 'function sanitize_recursive(')
    . qrSegment($source, 'function sendMessageService(', 'function isValidInvitationCode(');
eval(str_replace('__DIR__', var_export(dirname(__DIR__), true), $sections));
$index = file_get_contents(__DIR__ . '/../index.php');
$selectionCode = qrSegment($index, "    \$links = \$DataUserOut['links'] ?? null;\n    \$selection =", "} elseif (preg_match('/changestatus_");
$selectLinks = static function (array $links, string $position) use ($selectionCode): void {
    $from_id = 7;
    $textbotlang = ['users'=>['status'=>['configReadError'=>'invalid selection']]];
    $DataUserOut = ['links'=>$links];
    $dataget = [2=>$position];
    eval($selectionCode);
};
$panel = ['type'=>'marzban','config'=>'offconfig','sublink'=>'onsublink'];
$setting = ['keyboardmain'=>'{}','status_keyboard_config'=>'0'];
$photoResult = ['ok'=>true];
$requests = [];
$short = 'https://service.invalid/sub?token=test&other=value';
$long = 'https://service.invalid/' . str_repeat('ک', 700) . '?q=<test>&n=3';
$dir = sys_get_temp_dir() . '/mirza-qr-' . bin2hex(random_bytes(6));
$cwd = getcwd();
mkdir($dir, 0700);
$log = $dir . '/error_log';
ini_set('error_log', $log);
try {
    chdir($dir);
    qrCheck(createqrcode('') === null && createqrcode(null) === null && createqrcode("\xff") === null, 'empty and invalid UTF-8 rejected');
    qrCheck(createqrcode(str_repeat('x', 1271)) !== null && createqrcode(str_repeat('x',1272)) === null
        && createqrcode(str_repeat('ک',636)) === null, 'level H byte capacity including UTF-8 ECI');
    $default = (new ReflectionFunction('sendMessageService'))->getParameters()[8]->getDefaultValue();
    qrCheck($default === dirname(__DIR__) . '/images.jpg' && str_contains($source, "function DirectPayment(\$order_id, \$image = __DIR__ . '/images.jpg')"), 'gateway default resolves from bot root');
    sendMessageService($panel, [], $short, 'demo', 'keyboard', '<code>'.$short.'</code>', 'inv', 7);
    $media = $requests[0][1]['photo'];
    qrCheck(count($requests) === 1 && $media instanceof CURLStringFile && $media->mime === 'image/png'
        && getimagesizefromstring($media->data)[0] === getimagesize($default)[0]
        && $requests[0][1]['caption'] === '<code>'.qrEscape($short).'</code>', 'one in-memory QR uses the default background from any working directory');
    $requests = [];
    sendQrOrText(7, $short, 'caption', null, $dir . '/missing.jpg');
    qrCheck(count($requests) === 1 && getimagesizefromstring($requests[0][1]['photo']->data)[0] === 520, 'missing image uses original PNG without filesystem warnings');
    $requests = [];
    sendMessageService($panel, [], $long, 'demo', 'keyboard', 'Your service', 'inv', 7);
    $text = $requests[0][1];
    qrCheck(count($requests) === 1 && $requests[0][0] === 'sendmessage' && $text['chat_id'] === 7
        && $text['text'] === "Your service\n<code>" . qrEscape($long) . '</code>'
        && $text['reply_markup'] === 'keyboard' && json_decode($text['link_preview_options'], true)['is_disabled'], 'oversized link falls back once with escaped text and previews disabled');
    $requests = [];
    sendMessageService($panel, [], $long, 'demo', null, '<code>'.$long.'</code>', 'inv', 7);
    qrCheck(count($requests) === 1 && $requests[0][1]['text'] === '<code>'.qrEscape($long).'</code>', 'preserve an existing link exactly once');
    $requests = [];
    sendQrOrText(7, $short, str_repeat('😀',513));
    qrCheck(count($requests) === 1 && $requests[0][0] === 'sendmessage', 'caption threshold counts UTF-16 code units');
    $requests = [];
    $huge = $long . str_repeat('a',4300);
    $selectLinks([$huge], '0');
    qrCheck(count($requests) === 1 && $requests[0][0] === 'senddocument'
        && $requests[0][1]['document']->data === $huge, 'oversized Telegram text stays intact in a single document');
    $requests = [];
    $selectLinks([$long, $long, $short, null], '1520');
    qrCheck(array_column($requests,0) === ['sendmessage','sendphoto'], 'all-config callback delivers each valid link once');
    $requests = [];
    $selectLinks([$short], '1234');
    qrCheck(count($requests) === 1 && $requests[0][1]['text'] === 'invalid selection', 'unknown configuration index does not expose a link');
    $requests = [];
    $photoResult = ['ok'=>false,'error_code'=>400];
    sendQrOrText(7, $short, 'service');
    qrCheck(array_column($requests,0) === ['sendphoto','sendmessage'] && str_contains($requests[1][1]['text'], qrEscape($short)), 'definite media rejection falls back to one text');
    foreach ([null, ['ok'=>false], ['ok'=>false,'error_code'=>502], ['ok'=>false,'error_code'=>429]] as $photoResult) {
        $requests = [];
        sendQrOrText(7, $short, 'service');
        if (count($requests)!==1) throw new RuntimeException('Unexpected retry');
    }
    qrCheck(true, 'uncertain delivery and rate limits never trigger a duplicate');
    $requests = [];
    sendConfigFile(7, 'wireguard data', 'description', null, '../user');
    qrCheck(count($requests) === 1 && $requests[0][1]['document']->postname === 'user.conf'
        && $requests[0][1]['document']->data === 'wireguard data', 'WireGuard remains an in-memory configuration attachment');
    qrCheck(glob($dir.'/*') === [], 'no temporary link files or QR error logs');
} finally {
    chdir($cwd);
    if (is_file($log)) unlink($log);
    rmdir($dir);
}
