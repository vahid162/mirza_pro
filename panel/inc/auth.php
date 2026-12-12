<?php

function panel_cookie_options(): array
{
    // Both panel/ and api/keyboard need this cookie, including in subdirectory installs.
    $base = dirname($_SERVER['SCRIPT_NAME'] ?? '/panel/index.php', 2);
    return [
        'path' => rtrim($base, '/') . '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function panel_session_configure(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('MirzaPanel' . substr(hash('sha256', __DIR__), 0, 12));
        session_set_cookie_params(['lifetime' => 0] + panel_cookie_options());
    }
}

function panel_session_login(array $admin): void
{
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Session renewal failed');
    }
    $_SESSION = [
        'admin_user' => $admin['username'],
        'admin_id' => (string) $admin['id_admin'],
        'admin_version' => hash('sha256', $admin['password']),
        'login_time' => time(),
        'last_active' => time(),
    ];
}

function panel_session_logout(): void
{
    $_SESSION = [];
    setcookie(session_name(), '', ['expires' => 1] + panel_cookie_options());
    setcookie('XSRF-TOKEN', '', ['expires' => 1] + panel_cookie_options());
    session_destroy();
}

function panel_session_valid(array $admin, int $now): bool
{
    $login = $_SESSION['login_time'] ?? 0;
    $last = $_SESSION['last_active'] ?? 0;
    return ($admin['rule'] ?? null) === 'administrator'
        && isset($admin['id_admin'], $admin['username'], $admin['password'])
        && ($_SESSION['admin_user'] ?? null) === $admin['username']
        && ($_SESSION['admin_id'] ?? null) === (string) $admin['id_admin']
        && hash_equals(hash('sha256', $admin['password']), $_SESSION['admin_version'] ?? '')
        && $login > 0 && $login <= $last && $last <= $now
        && $now - $last < 1800 && $now - $login < 43200;
}

function panel_session_authenticated(): bool
{
    global $pdo;
    if (session_status() === PHP_SESSION_NONE) {
        panel_session_configure();
        if (!session_start()) {
            return false;
        }
    }
    if (empty($_SESSION['admin_user'])) {
        return false;
    }
    try {
        $statement = $pdo->prepare('SELECT id_admin, username, password, rule FROM admin WHERE username = ?');
        $statement->execute([$_SESSION['admin_user']]);
        $admin = $statement->fetch(PDO::FETCH_ASSOC);
        if ($admin && panel_session_valid($admin, time())) {
            $_SESSION['last_active'] = time();
            return true;
        }
    } catch (Exception $e) {
        error_log('Panel session validation failed');
    }
    panel_session_logout();
    return false;
}

function require_auth(): void
{
    if (!panel_session_authenticated()) {
        header('Location: login.php');
        exit;
    }
}

function csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE)
        session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check_value(mixed $token): bool
{
    $stored = $_SESSION['csrf'] ?? null;
    return is_string($stored) && $stored !== '' && is_string($token) && hash_equals($stored, $token);
}

function csrf_check_post(): void
{
    global $textbotlang;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_check_value($_POST['_csrf'] ?? null)) {
        http_response_code(403);
        die($textbotlang['panel']['configInvalidRequest']);
    }
}

function panel_action_fields(array $fields = []): void
{
    foreach (['_csrf' => csrf_token()] + $fields as $key => $value) {
        echo '<input type="hidden" name="' . htmlspecialchars($key) . '" value="' . htmlspecialchars((string) $value) . '">';
    }
}

function check_login_rate(string $ip): bool
{
    $file = sys_get_temp_dir() . '/panel_login_' . md5($ip);
    $data = @json_decode(@file_get_contents($file) ?: '{}', true) ?: [];
    $now = time();
    $data = array_filter($data, fn($t) => ($now - $t) < 900);
    if (count($data) >= 10)
        return false;
    $data[] = $now;
    @file_put_contents($file, json_encode(array_values($data)), LOCK_EX);
    return true;
}

function clear_login_rate(string $ip): void
{
    @unlink(sys_get_temp_dir() . '/panel_login_' . md5($ip));
}
