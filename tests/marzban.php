<?php
namespace MarzbanTest;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
set_error_handler(static function ($code, $message, $file, $line) {
    throw new \ErrorException($message, 0, $code, $file, $line);
});

// Exercise the real transport, API and driver without loading config.php or opening a socket.
function sourceFrom(string $file, string $start): string
{
    $code = file_get_contents(dirname(__DIR__) . '/' . $file);
    $pos = strpos($code, $start);
    if ($pos === false) {
        throw new RuntimeException("Entry point missing in $file");
    }
    return substr($code, $pos);
}
foreach (['CURLOPT_URL', 'CURLOPT_CUSTOMREQUEST', 'CURLOPT_RETURNTRANSFER', 'CURLOPT_TIMEOUT_MS', 'CURLOPT_HTTPHEADER',
    'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_SSL_VERIFYHOST', 'CURLOPT_FOLLOWLOCATION', 'CURLOPT_POSTFIELDS', 'CURLINFO_HTTP_CODE'] as $i => $option) {
    if (!defined($option)) define($option, $i + 1);
}
function curl_init() { return (object) ['options' => []]; }
function curl_setopt($handle, $option, $value) { $handle->options[$option] = $value; return true; }
function curl_exec($handle)
{
    global $responses, $calls;
    if (!$responses) throw new RuntimeException('Unexpected request or retry');
    $calls[] = $handle->options;
    $handle->response = array_shift($responses);
    return $handle->response['body'];
}
function curl_errno($handle) { return $handle->response['errno']; }
function curl_getinfo($handle, $option) { return $handle->response['status']; }
function usleep($duration) { $GLOBALS['delays'][] = $duration; }
function select($table, $field, $key, $value, $mode)
{
    global $panel;
    return $table === 'marzban_panel' && $panel[$key] === $value ? $panel : false;
}
function update($table, $field, $value, $key, $where)
{
    global $panel, $writes;
    if ($table !== 'marzban_panel' || $field !== 'datelogin' || $panel[$key] !== $where) {
        throw new RuntimeException('Unexpected database write');
    }
    $panel[$field] = $value;
    ++$writes;
}
function panelProtocolsConfigured($config) { return true; }
function absoluteSubscriptionUrl($url, $base) { return str_starts_with($url, '/') ? $base . $url : $url; }
function isBase64($value) { return is_string($value) && base64_encode(base64_decode($value)) === $value; }
class ManagePanel
{
    public function DataUser($location, $username)
    {
        return $GLOBALS['driver']->read($GLOBALS['vars']);
    }
    public function Modifyuser($username, $location, $config)
    {
        return $GLOBALS['driver']->modify($GLOBALS['vars'] + ['config' => $config]);
    }
}
foreach (['request.php' => 'class CurlRequest', 'panels/Api/Marzban.php' => 'function marzbanFailure(',
    'panels/BasePanelDriver.php' => 'abstract class BasePanelDriver',
    'panels/Drivers/Marzban.php' => 'class MarzbanPanelDriver'] as $file => $entry) {
    eval('namespace MarzbanTest; use \stdClass; ' . sourceFrom($file, $entry));
}
function check($condition, string $label)
{
    if (!$condition) throw new RuntimeException($label);
    ++$GLOBALS['checks'];
}
function reply(int $status, $body = [], int $errno = 0): array
{
    return ['status' => $status, 'body' => is_array($body) ? json_encode($body) : $body, 'errno' => $errno];
}
function fixture(...$queue)
{
    global $responses, $calls, $panel, $writes, $delays, $vars;
    $calls = $delays = [];
    $writes = 0;
    $responses = $queue;
    $panel = [
        'name_panel' => 'sample-panel', 'code_panel' => 'code', 'url_panel' => 'https://never-connect.invalid/panel',
        'username_panel' => 'admin', 'password_panel' => 'dummy-password',
        'datelogin' => json_encode(['time' => date('Y/m/d H:i:s'), 'access_token' => 'cached-token']),
        'version_panel' => '0', 'inbounds' => '[1]', 'proxies' => '{}', 'on_hold_test' => '1', 'conecton' => 'on',
    ];
    $vars = [
        'username' => 'testuser', 'usernameC' => 'testuser', 'name_panel' => 'sample-panel',
        'Get_Data_Panel' => $panel, 'panel' => $panel, 'Get_Data_Product' => ['name_product' => 'usertest'],
        'expire' => time() + 86400, 'data_limit' => 5000, 'note' => '', 'invoice' => false,
        'DataUserOut' => ['status' => 'active'],
    ];
}
function methods(): array { return array_column($GLOBALS['calls'], CURLOPT_CUSTOMREQUEST); }
$driver = new MarzbanPanelDriver(new ManagePanel());
$checks = 0;
$user = ['username' => 'testuser', 'subscription_url' => '/sub/test', 'links' => ['link-1'],
    'status' => 'active', 'expire' => null, 'data_limit' => null, 'used_traffic' => 0];
$ok = reply(200, $user);
$timeout = reply(0, false, 28);
$badGateway = reply(502, 'private upstream response');
$badAuth = reply(401, ['detail' => 'Incorrect username or password']);
$login = reply(200, ['access_token' => 'new-token']);

fixture();
check(!empty(token_panel('unknown')['error']) && !empty(getuser('testuser', 'unknown')['error']) && !$calls, 'Missing panel requested');
foreach ([null, false, [], '', ' ', "bad\r\ntoken", '0', 'null', 'FALSE', str_repeat('a', 17000)] as $invalid) {
    fixture($login, $ok);
    $panel['datelogin'] = json_encode(['access_token' => $invalid, 'time' => date('Y/m/d H:i:s')]);
    check($driver->read($vars)['status'] === 'active' && methods() === ['POST', 'GET'] && $writes === 1,
        'Invalid cached credential reused');
}
foreach (['invalid', date('Y/m/d H:i:s', time() + 3600), date('Y/m/d H:i:s', time() - 3700)] as $date) {
    fixture($login);
    $panel['datelogin'] = json_encode(['access_token' => 'old', 'time' => $date]);
    check(token_panel('code')['access_token'] === 'new-token', 'Invalid login date reused');
}
foreach ([$badAuth, $timeout, $badGateway, reply(200, null), reply(200, ['access_token' => ' ']),
    reply(200, ['detail' => 'bad', 'access_token' => 'valuable']), reply(500, ['access_token' => 'valuable'])] as $failedLogin) {
    fixture($failedLogin);
    $panel['datelogin'] = null;
    $failed = getuser('testuser', 'sample-panel');
    check(!empty($failed['error']) && methods() === ['POST'] && $writes === 0, 'Login failure propagated invalid token');
    check(!str_contains(json_encode($failed), 'valuable'), 'Failed login leaked a token');
}
fixture($badAuth, $login, $ok);
check($driver->read($vars)['status'] === 'active' && methods() === ['GET', 'POST', 'GET'] && $writes === 1,
    'Authentication refresh did not stay bounded');
check(in_array('Authorization: Bearer new-token', $calls[2][CURLOPT_HTTPHEADER], true), 'Refreshed token not used');
foreach ($calls as $opts) {
    check($opts[CURLOPT_SSL_VERIFYPEER] === true && $opts[CURLOPT_SSL_VERIFYHOST] === 2
        && $opts[CURLOPT_FOLLOWLOCATION] === false && $opts[CURLOPT_TIMEOUT_MS] > 0, 'Unsafe Marzban transport');
}
fixture($badAuth, $login, $badAuth);
check($driver->read($vars)['status'] === 'Unsuccessful' && methods() === ['GET', 'POST', 'GET'], 'Repeated authentication replay');
foreach (['Not authenticated', 'Could not validate credentials', 'Token has expired.'] as $authMessage) {
    $denied = reply(403, ['detail' => $authMessage]);
    fixture($denied, $login, $ok);
    check($driver->read($vars)['status'] === 'active' && methods() === ['GET', 'POST', 'GET'], 'Expired credential not refreshed');
    fixture($denied);
    check($driver->remove($vars)['status'] === 'Unsuccessful' && methods() === ['DELETE'], 'Denied write replayed');
}
foreach (['Forbidden', 'Not enough permissions', 'Access denied', ['message' => 'unknown']] as $reason) {
    fixture(reply(403, ['detail' => $reason]));
    check($driver->read($vars)['msg'] === 'authorization_denied' && methods() === ['GET'] && $writes === 0,
        'Generic authorization failure triggered a refresh');
}
fixture($login, reply(403, ['detail' => 'Invalid token']));
$panel['datelogin'] = null;
check($driver->read($vars)['msg'] === 'authentication_failed' && methods() === ['POST', 'GET'], 'Unnecessary fresh login replay');
foreach ([$timeout, $badGateway] as $transient) {
    fixture($transient, $ok);
    check($driver->read($vars)['status'] === 'active' && methods() === ['GET', 'GET'] && count($delays) === 1, 'Read retry missing');
    fixture($transient, $transient);
    check($driver->read($vars)['status'] === 'Unsuccessful' && count($calls) === 2, 'Read retry not bounded');
    foreach (['create' => 'POST', 'remove' => 'DELETE', 'modify' => 'PUT', 'resetUsage' => 'POST', 'revokeSub' => 'POST'] as $op => $method) {
        fixture($transient);
        $result = $driver->$op($vars + ['config' => ['status' => 'disabled']]);
        check(in_array($result['status'], [false, 'Unsuccessful'], true) && !empty($result['outcome_unknown'])
            && methods() === [$method], 'Ambiguous mutation replayed or classified as successful');
        check(!str_contains(json_encode($result), 'private'), 'Failed mutation leaked the response');
    }
}
fixture(reply(526, 'private certificate error'));
check($driver->read($vars)['msg'] === 'upstream_tls_error' && count($calls) === 1, 'HTTP 526 retried or misclassified');
fixture(reply(0, false, 60));
check($driver->read($vars)['msg'] === 'tls_verification_failed' && count($calls) === 1, 'TLS validation retried');
fixture($badAuth);
check($driver->changeStatus($vars)['status'] === 'Unsuccessful' && methods() === ['PUT'], 'Failed status change reported success');
fixture($timeout);
$uncertain = $driver->extendService($vars + ['inbounds' => [], 'data_limit_new' => 1000, 'time_new' => 0]);
check(!empty($uncertain['outcome_unknown']) && methods() === ['PUT'], 'Uncertain renewal metadata lost');
fixture(reply(404, ['detail' => 'User not found']));
check($driver->read($vars)['msg'] === 'User not found', 'Authoritative missing account lost');
foreach ([reply(500, ['detail' => 'User not found']), reply(200, ['detail' => 'User not found']), reply(200, 'html'),
    reply(200, ['username' => 'testuser']), reply(200, ['username' => 'other'] + $user),
    reply(200, ['success' => false] + $user), reply(200, ['status' => 'failed'] + $user)] as $bad) {
    fixture($bad);
    $result = $driver->read($vars);
    check($result['status'] === 'Unsuccessful' && $result['msg'] !== 'User not found', 'Incorrectly confirmed account removal');
}
fixture(reply(200, ['detail' => 'failure']));
check($driver->revokeSub($vars)['status'] === 'Unsuccessful' && methods() === ['POST'], 'Failed revocation reported success');
foreach (['links', 'subscription_url'] as $missing) {
    $partial = $user;
    unset($partial[$missing]);
    fixture($ok, reply(200, $partial));
    check($driver->revokeSub($vars)['status'] === 'Unsuccessful', 'Incomplete refresh reported success');
    fixture(reply(200, $partial));
    check($driver->create($vars)['status'] === 'Unsuccessful', 'Incomplete creation reported success');
}
fixture($ok, $ok);
$revoked = $driver->revokeSub($vars);
check($revoked['status'] === 'successful' && $revoked['configs'] === ['link-1']
    && $revoked['subscription_url'] === 'https://never-connect.invalid/panel/sub/test', 'Subscription refresh failed');
fixture($ok);
check($driver->create($vars)['status'] === 'successful' && json_decode($calls[0][CURLOPT_POSTFIELDS], true)['status'] === 'on_hold',
    'Normal on-hold user creation changed');
foreach (['0', '1'] as $version) {
    fixture($ok);
    $panel['version_panel'] = $vars['Get_Data_Panel']['version_panel'] = $version;
    $vars['Data_Config'] = ['type' => 'location_transfer'];
    check($driver->create($vars)['status'] === 'successful', 'Location transfer create failed');
    $sent = json_decode($calls[0][CURLOPT_POSTFIELDS], true);
    check($sent['status'] === 'active' && !isset($sent['on_hold_expire_duration'])
        && $sent['expire'] === ($version === '1' ? date('c', $vars['expire']) : $vars['expire']), 'Transferred expiry or status changed');
}
fixture(reply(200, ['id' => 4, 'name' => 'test', 'api_port' => 4040]), reply(200, ['id' => 4]));
check(Modifyuser_node('sample-panel', 4, ['name' => 'new'])['id'] === 4 && methods() === ['GET', 'PUT']
    && json_decode($calls[1][CURLOPT_POSTFIELDS], true)['api_port'] === 4040, 'Node edit lost original port');
fixture(reply(200, 'not JSON'));
check(!empty(Modifyuser_node('sample-panel', 4, [])['error']) && methods() === ['GET'], 'Node update proceeded after failed read');
fixture(reply(200, []));
(new CurlRequest('https://never-connect.invalid'))->get();
check($calls[0][CURLOPT_SSL_VERIFYPEER] === false, 'Other driver default unexpectedly changed');
echo "marzban: PASS ($checks checks)\n";
