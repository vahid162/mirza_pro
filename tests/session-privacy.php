<?php
// Offline exercises of the deployed helpers with synthetic credentials and in-memory records.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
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
    if ($start === false || $end === false) throw new RuntimeException("Test boundary missing at $from");
    return substr($source, $start, $end - $start);
}

$root = dirname(__DIR__);
require $root . '/panel/inc/auth.php';
$utils = file_get_contents($root . '/api/utils.php');
eval(substr($utils, strpos($utils, 'function apiPublicFields')));
$verify = file_get_contents($root . '/api/verify.php');
eval(segment($verify, 'function normalize_init_value', '$rawInput = file_get_contents'));
$mini = file_get_contents($root . '/api/miniapp.php');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE admin (id_admin INTEGER, username TEXT, password TEXT, rule TEXT)');
$pdo->exec("INSERT INTO admin VALUES (1,'demo','digest','administrator')");
$admin = $pdo->query('SELECT * FROM admin')->fetch(PDO::FETCH_ASSOC);
$_SERVER['HTTPS'] = 'on';
foreach (['/panel/login.php' => '/', '/bot/v2/panel/login.php' => '/bot/v2/', '/bot/v2/api/keyboard' => '/bot/v2/'] as $script => $path) {
    $_SERVER['SCRIPT_NAME'] = $script;
    check(panel_cookie_options()['path'] === $path, 'Wrong cookie scope');
}
$sessionDir = sys_get_temp_dir() . '/mirza-session-' . bin2hex(random_bytes(6));
mkdir($sessionDir, 0700);
try {
    session_save_path($sessionDir);
    panel_session_configure();
    $options = session_get_cookie_params();
    check($options['secure'] && $options['httponly'] && $options['samesite'] === 'Lax', 'Cookie options');
    check((bool) ini_get('session.use_strict_mode') && (bool) ini_get('session.use_only_cookies'), 'Session options');
    session_start();
    $oldId = session_id();
    check(!csrf_check_value('') && !csrf_check_value([]), 'Missing CSRF rejected');
    $oldToken = csrf_token();
    check(csrf_check_value($oldToken) && !csrf_check_value('wrong'), 'CSRF comparison');
    panel_session_login($admin);
    check(session_id() !== $oldId && !csrf_check_value($oldToken), 'Login rotates session and CSRF');
    check(hasAdminSession() && panel_session_authenticated(), 'Keyboard API and panel share authentication');
    $now = time();
    check(!panel_session_valid($admin, $now + 1800), 'Idle deadline');
    $_SESSION['last_active'] = $now + 43200;
    check(!panel_session_valid($admin, $now + 43200), 'Absolute deadline');
    $_SESSION['last_active'] = $now;
    check(!panel_session_valid(['rule'=>'operator'] + $admin, $now), 'Revoked role');
    check(!panel_session_valid(['id_admin'=>2] + $admin, $now), 'Account replacement');
    $pdo->exec("UPDATE admin SET password='changed'");
    check(!hasAdminSession() && empty($_SESSION), 'Password change invalidates prior sessions');
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    foreach (glob($sessionDir . '/sess_*') as $path) unlink($path);
    rmdir($sessionDir);
}

$pdo->exec('CREATE TABLE logs_api (header TEXT, data TEXT, time TEXT, ip TEXT, actions TEXT)');
$private = ['Api_Token'=>'private', 'bot_token'=>'private', 'webhook_secret'=>'private',
    'password_panel'=>'private','secret_code'=>'private','datelogin'=>'private','authorization'=>'private'];
$public = apiPublicFields(['list'=>[$private + ['id'=>7]]]);
check($public === ['list'=>[['id'=>7]]], 'Nested response credentials');
$pdoShim = $pdo;
// SQLite spells INSERT IGNORE differently. Only translate this clause in the test fixture.
$pdo = new class($pdoShim) {
    public function __construct(private PDO $db) {}
    public function prepare(string $sql) { return $this->db->prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql)); }
};
$_SERVER['REQUEST_METHOD'] = 'POST';
logApiRequest(['X-Telegram-Init-Data'=>'private','Cookie'=>'private'], ['nested'=>[$private], 'data'=>'private'], 'user_add');
$pdo = $pdoShim;
$log = $pdo->query('SELECT * FROM logs_api')->fetch(PDO::FETCH_ASSOC);
check(!str_contains(json_encode($log), 'private') && $log['actions'] === 'user_add', 'Logs only contain metadata');

function signedQuery(int $date): string
{
    $values = ['auth_date'=>$date,'user'=>json_encode(['id'=>17,'first_name'=>'نمونه'])];
    $secret = hash_hmac('sha256', 'fixture', 'WebAppData', true);
    $values['hash'] = hash_hmac('sha256', "auth_date=$date\nuser=" . $values['user'], $secret);
    return http_build_query($values);
}
check(validate_telegram_init_data(signedQuery(time()), 'fixture')['id'] === 17, 'Signed Telegram identity');
foreach ([signedQuery(time()-86401), signedQuery(time()+120), signedQuery(time()).'&hash=invalid', ['hash'=>[]]] as $bad) {
    $rejected = false;
    try { validate_telegram_init_data($bad, 'fixture'); }
    catch (InvalidArgumentException|RuntimeException $error) { $rejected = true; }
    check($rejected, 'Invalid init data must be rejected');
}
function update($table, $field, $value, $where, $id): void
{
    global $pdo;
    check([$table,$field,$where] === ['user','token','id'], 'Only the Mini App token is changed');
    $pdo->prepare('UPDATE user SET token=? WHERE id=?')->execute([$value,$id]);
}
function select($table, $columns, $field, $value, $mode)
{
    global $pdo;
    check([$table,$field] === ['user','token'], 'Lookup by token');
    $stmt = $pdo->prepare('SELECT * FROM user WHERE token=?');
    $stmt->execute([$value]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}
$pdo->exec('CREATE TABLE user (id INTEGER, token TEXT)');
$pdo->exec("INSERT INTO user VALUES (17,NULL),(20,'unchanged')");
$userId = 17;
eval(segment($verify, '$randomString = miniSessionIssue()', '} catch ('));
eval(segment($verify, "update('user', 'token',", 'respond_json(200'));
$issued = hexdec(substr($randomString, 0, 8));
$stored = $pdo->query('SELECT token FROM user WHERE id=17')->fetchColumn();
check($stored === hash('sha256', $randomString), 'Only a digest is stored');
check($pdo->query('SELECT token FROM user WHERE id=20')->fetchColumn() === 'unchanged', 'Other users unaffected');
check(miniSessionDigest($randomString, $issued+21599) === $stored, 'Before six hours');
check(miniSessionDigest($randomString, $issued+21600) === null, 'After six hours');
check(miniSessionDigest($randomString, $issued-1) === null, 'Future bearer');
check(miniSessionDigest($stored, time()) === null, 'Digest is not a bearer');
$guard = segment($mini, '$authorization =', 'if ($method !== "GET")');
foreach ([$randomString, $stored, str_repeat('f', 40), miniSessionIssue()] as $credential) {
    $headers = ['Authorization'=>'Bearer ' . $credential];
    $data = ['user_id'=>20];
    http_response_code(200);
    ob_start();
    eval($guard);
    ob_end_clean();
    check($credential === $randomString ? $data['user_id'] === 17 : http_response_code() === 403, 'Mini App authentication and account scope');
}
foreach (glob($root . '/panel/*.php') as $file) {
    check(!str_contains(file_get_contents($file), '_csrf='), 'CSRF must not be sent in links');
}
$bundle = file_get_contents($root . '/app/assets/index-C-2a0Dur.js');
check(!str_contains($bundle, 'Stringified session:') && !str_contains($bundle, 'initDataUnsafe:H'), 'No session debug payload');
echo "session-privacy: PASS ($count checks)\n";
