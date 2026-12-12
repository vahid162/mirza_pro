<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../request.php';
date_default_timezone_set('Asia/Tehran');

// Only sanitized error codes leave this layer. In particular, never turn an auth,
// proxy or transport failure into a "User not found" result.
function marzbanFailure(string $error, int $http = 0, int $errno = 0): array
{
    return ['error' => $error, 'msg' => $error, 'status' => $http ?: null, 'body' => null,
        'http_status' => $http, 'curl_errno' => $errno];
}

function marzbanTransportError(array $response): ?array
{
    $http = (int) ($response['status'] ?? 0);
    $errno = (int) ($response['curl_errno'] ?? 0);
    if ($errno || !empty($response['error'])) {
        $error = match ($errno) {
            28 => 'timeout',
            51, 60, 77, 83, 90 => 'tls_verification_failed',
            default => 'curl_error',
        };
        return marzbanFailure($error, $http, $errno);
    }
    if ($http >= 200 && $http < 300) {
        return null;
    }
    $error = match ($http) {
        401 => 'authentication_failed',
        403 => marzbanAuthDenied($response['body'] ?? '') ? 'authentication_failed' : 'authorization_denied',
        502 => 'bad_gateway',
        526 => 'upstream_tls_error',
        default => 'http_error',
    };
    return marzbanFailure($error, $http);
}

// Some panels return 403 for invalid credentials as well as insufficient access.
// Refresh only on explicit credential errors, never on a generic 403 or proxy page.
function marzbanAuthDenied(string $body): bool
{
    $detail = json_decode($body, true)['detail'] ?? null;
    return is_string($detail) && in_array(strtolower(trim($detail, " \t\r\n.")), [
        'not authenticated', 'could not validate credentials', 'invalid authentication credentials',
        'invalid token', 'invalid access token', 'invalid or expired token', 'token has expired',
        'token expired', 'expired token', 'token is expired', 'signature has expired',
    ], true);
}

function marzbanValidToken($token): bool
{
    return is_string($token) && strlen($token) <= 16384 && !in_array(strtolower($token), ['0', 'false', 'null'], true)
        && preg_match('#\A[A-Za-z0-9._+/~-]+=*\z#', $token) === 1;
}

function marzbanCachedLogin(array $panel): ?array
{
    $raw = $panel['datelogin'] ?? null;
    $login = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($login) || !marzbanValidToken($login['access_token'] ?? null)
        || !is_string($login['time'] ?? null) || !preg_match('/^\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2}$/D', $login['time'])) {
        return null;
    }
    $stamp = strtotime($login['time']);
    if ($stamp === false || date('Y/m/d H:i:s', $stamp) !== $login['time']) {
        return null;
    }
    $age = time() - $stamp;
    return $age >= 0 && $age < 3600 ? $login : null;
}

function marzbanValidUrl($url): bool
{
    if (!is_string($url) || preg_match('/[\x00-\x20\x7f]/', $url)) {
        return false;
    }
    $parts = parse_url($url);
    return isset($parts['host']) && in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
        && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
}

function marzbanLogin(array $panel): array
{
    if (!marzbanValidUrl($panel['url_panel'] ?? null) || str_contains($panel['url_panel'], '?')
        || empty($panel['name_panel']) || !is_string($panel['username_panel'] ?? null) || $panel['username_panel'] === ''
        || !is_string($panel['password_panel'] ?? null) || $panel['password_panel'] === '') {
        return marzbanFailure('panel_config_invalid');
    }
    $req = new CurlRequest(rtrim($panel['url_panel'], '/') . '/api/admin/token', true);
    $req->setHeaders(['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json']);
    $response = $req->post(['username' => $panel['username_panel'], 'password' => $panel['password_panel']]);
    $body = json_decode($response['body'] ?? '', true);
    $error = marzbanTransportError($response);
    if ($error || !marzbanValidToken($body['access_token'] ?? null) || !empty($body['detail']) || !empty($body['error'])) {
        $error ??= marzbanFailure('authentication_failed', (int) $response['status']);
        if (($body['detail'] ?? '') === 'Incorrect username or password') {
            $error['detail'] = 'Incorrect username or password';
        }
        return $error;
    }
    $login = ['time' => date('Y/m/d H:i:s'), 'access_token' => $body['access_token']];
    update('marzban_panel', 'datelogin', json_encode($login), 'name_panel', $panel['name_panel']);
    return $login;
}

function token_panel($code_panel, $verify = true)
{
    $panel = select('marzban_panel', '*', 'code_panel', $code_panel, 'select');
    if (!is_array($panel)) {
        return marzbanFailure('panel_not_found');
    }
    return ($verify ? marzbanCachedLogin($panel) : null) ?? marzbanLogin($panel);
}

// At most two attempts for a GET, including an expired cached credential refresh.
// A timeout or gateway failure after a write is ambiguous and must be reconciled.
function marzbanRequest($location, string $method, string $path, ?array $payload = null, ?array $panel = null): array
{
    $panel ??= select('marzban_panel', '*', 'name_panel', $location, 'select');
    if (!is_array($panel)) {
        return marzbanFailure('panel_not_found');
    }
    if (!marzbanValidUrl($panel['url_panel'] ?? null) || str_contains($panel['url_panel'], '?')
        || preg_match('~/(?:\.{0,2})(?:/|\?|$)~', $path)) {
        return marzbanFailure('panel_config_invalid');
    }
    $url = rtrim($panel['url_panel'], '/') . '/api/' . $path;
    $encoded = $payload === null ? null : json_encode($payload);
    if ($encoded === false) {
        return marzbanFailure('invalid_request_data');
    }
    $cached = marzbanCachedLogin($panel);
    $auth = $cached ?? marzbanLogin($panel);
    for ($attempt = 0; $attempt < 2; $attempt++) {
        if (!marzbanValidToken($auth['access_token'] ?? null)) {
            return $auth;
        }
        $req = new CurlRequest($url, true);
        $req->setHeaders(['Accept: application/json']);
        if ($encoded !== null) {
            $req->setHeaders(['Content-Type: application/json']);
        }
        $req->setBearerToken($auth['access_token']);
        $response = match ($method) {
            'GET' => $req->get(),
            'POST' => $req->post($encoded),
            'PUT' => $req->put($encoded),
            'DELETE' => $req->delete(),
        };
        $error = marzbanTransportError($response);
        if ($error === null) {
            return $response;
        }
        if ($method === 'GET' && $attempt === 0) {
            if ($error['error'] === 'authentication_failed' && $cached !== null) {
                $auth = marzbanLogin($panel);
                continue;
            }
            if (in_array($error['error'], ['timeout', 'bad_gateway'], true)) {
                usleep(100000);
                continue;
            }
        }
        if ($method !== 'GET' && ($error['http_status'] >= 500 || $error['curl_errno'])) {
            $error['outcome_unknown'] = true;
        }
        if ($method === 'GET' && $error['http_status'] === 404 && !$error['curl_errno']
            && (json_decode($response['body'] ?? '', true)['detail'] ?? null) === 'User not found') {
            $error['msg'] = 'User not found';
        }
        return $error;
    }
}

function getuser($username_account, $location)
{
    $response = marzbanRequest($location, 'GET', 'user/' . rawurlencode($username_account));
    if (!empty($response['error'])) {
        return $response;
    }
    $user = json_decode($response['body'] ?? '', true);
    if (($user['username'] ?? null) !== $username_account || !empty($user['detail']) || !empty($user['error'])
        || ($user['success'] ?? true) !== true) {
        return marzbanFailure('invalid_user_response', (int) $response['status']);
    }
    return $response;
}

function Get_Nodes($location)
{
    $response = marzbanRequest($location, 'GET', 'nodes');
    if (!empty($response['error'])) {
        return $response;
    }
    $data = json_decode($response['body'] ?? '', true);
    $nodes = $data['nodes'] ?? $data;
    if (!is_array($nodes) || !array_is_list($nodes)) {
        return marzbanFailure('invalid_nodes_response', (int) $response['status']);
    }
    foreach ($nodes as $node) {
        if (!isset($node['id'], $node['name'], $node['status'])) {
            return marzbanFailure('invalid_nodes_response', (int) $response['status']);
        }
    }
    return $response;
}

function Get_usage_Nodes($location)
{
    $response = marzbanRequest($location, 'GET', 'nodes/usage');
    if (!empty($response['error'])) {
        return $response;
    }
    $data = json_decode($response['body'] ?? '', true);
    if (!is_array($data['usages'] ?? null) || !array_is_list($data['usages'])) {
        return marzbanFailure('invalid_node_usage', (int) $response['status']);
    }
    foreach ($data['usages'] as $usage) {
        if (!isset($usage['node_id']) || !is_numeric($usage['uplink'] ?? null) || !is_numeric($usage['downlink'] ?? null)) {
            return marzbanFailure('invalid_node_usage', (int) $response['status']);
        }
    }
    return $response;
}

function Get_Node($location, $Nodeid)
{
    $response = marzbanRequest($location, 'GET', 'node/' . rawurlencode((string) $Nodeid));
    if (!empty($response['error'])) {
        return $response;
    }
    $node = json_decode($response['body'] ?? '', true);
    if (!isset($node['id'], $node['name']) || (string) $node['id'] !== (string) $Nodeid) {
        return marzbanFailure('invalid_node_response', (int) $response['status']);
    }
    return $response;
}

function getusers($location, $status)
{
    $response = marzbanRequest($location, 'GET', 'users?status=' . rawurlencode($status));
    if (!empty($response['error'])) {
        return $response;
    }
    $data = json_decode($response['body'] ?? '', true);
    if (!is_array($data['users'] ?? null) || !array_is_list($data['users'])) {
        return marzbanFailure('invalid_users_response', (int) $response['status']);
    }
    foreach ($data['users'] as $user) {
        if (!is_string($user['username'] ?? null) || $user['username'] === ''
            || !is_string($user['status'] ?? null) || $user['status'] === '') {
            return marzbanFailure('invalid_users_response', (int) $response['status']);
        }
    }
    return $data;
}

function getinbounds($location)
{
    $response = marzbanRequest($location, 'GET', 'inbounds');
    $inbounds = json_decode($response['body'] ?? '', true);
    return is_array($inbounds) && !isset($inbounds['detail']) ? $inbounds : null;
}

function ResetUserDataUsage($username_account, $location)
{
    return marzbanRequest($location, 'POST', 'user/' . rawurlencode($username_account) . '/reset');
}

function revoke_sub($username_account, $location)
{
    return marzbanRequest($location, 'POST', 'user/' . rawurlencode($username_account) . '/revoke_sub');
}

function adduser($location, $data_limit, $username_ac, $timestamp, $note = '', $data_limit_reset = 'no_reset', $name_product = false, bool $preserveExpiry = false)
{
    $marzban_list_get = select("marzban_panel", "*", "name_panel", $location, "select");
    if (!is_array($marzban_list_get)) {
        return marzbanFailure('panel_not_found');
    }
    if ($marzban_list_get['inbounds'] != null and $marzban_list_get['inbounds'] != "null") {
        if ($name_product != false and $name_product != "usertest") {
            $stmt = $GLOBALS['pdo']->prepare("SELECT * FROM product WHERE name_product = ? AND (Location = ? OR Location = '/all') ORDER BY Location = '/all' LIMIT 1");
            $stmt->execute([$name_product, $location]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($product == false || $product['inbounds'] == false) {
                $inbounds = json_decode($marzban_list_get['inbounds'], true);
            } else {
                $inbounds = json_decode($product['inbounds'], true);
                $marzban_list_get['proxies'] = $product['proxies'];
            }
        } else {
            $inbounds = json_decode($marzban_list_get['inbounds'], true);
        }
    }
    if ($marzban_list_get['version_panel'] == "1" ? empty($inbounds) : !panelProtocolsConfigured($marzban_list_get['proxies'])) {
        return panelProtocolsMissingError($marzban_list_get['name_panel']);
    }
    if ($marzban_list_get['version_panel'] == "1") {
        $data = array(
            "proxy_settings" => new stdClass(),
            "data_limit" => $data_limit,
            "username" => $username_ac,
            "note" => $note,
            "data_limit_reset_strategy" => $data_limit_reset
        );
        if (isset($inbounds)) {
            $data['group_ids'] = $inbounds;
        }
        if ($name_product == "usertest") {
            if ($marzban_list_get['on_hold_test'] == "0") {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = date('c', $timestamp);
                }
            } else {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = 0;
                    $data["status"] = "on_hold";
                    $data["on_hold_expire_duration"] = $timestamp - time();
                }
            }
        } else {
            if ($marzban_list_get['conecton'] == "offconecton") {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = date('c', $timestamp);
                }
            } else {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = 0;
                    $data["status"] = "on_hold";
                    $data["on_hold_expire_duration"] = $timestamp - time();
                }
            }
        }
    } else {
        $data = array(
            "proxies" => json_decode($marzban_list_get['proxies']),
            "data_limit" => $data_limit,
            "username" => $username_ac,
            "note" => $note,
            "data_limit_reset_strategy" => $data_limit_reset
        );
        if (isset($inbounds)) {
            $data['inbounds'] = $inbounds;
        }
        if ($name_product == "usertest") {
            if ($marzban_list_get['on_hold_test'] == "0") {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = $timestamp;
                }
            } else {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = 0;
                    $data["status"] = "on_hold";
                    $data["on_hold_expire_duration"] = $timestamp - time();
                }
            }
        } else {
            if ($marzban_list_get['conecton'] == "offconecton") {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = $timestamp;
                }
            } else {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = 0;
                    $data["status"] = "on_hold";
                    $data["on_hold_expire_duration"] = $timestamp - time();
                }
            }
        }
    }
    if ($preserveExpiry) {
        unset($data['on_hold_expire_duration']);
        $data['status'] = 'active';
        $data['expire'] = $timestamp && $marzban_list_get['version_panel'] == '1' ? date('c', $timestamp) : (int) $timestamp;
    }
    return marzbanRequest($location, 'POST', 'user', $data, $marzban_list_get);
}

function Get_System_Stats($location)
{
    $response = marzbanRequest($location, 'GET', 'system');
    $stats = json_decode($response['body'] ?? '', true);
    return isset($stats['total_user'], $stats['version'], $stats['mem_total'], $stats['mem_used'],
        $stats['outgoing_bandwidth'], $stats['incoming_bandwidth']) ? $stats : null;
}

function removeuser($location, $username)
{
    return marzbanRequest($location, 'DELETE', 'user/' . rawurlencode($username));
}

function removenode($location, $nodeid)
{
    return marzbanRequest($location, 'DELETE', 'node/' . rawurlencode((string) $nodeid));
}

function Modifyuser($location, $username, array $data)
{
    return marzbanRequest($location, 'PUT', 'user/' . rawurlencode($username), $data);
}

function Modifyuser_node($location, $id_node, array $data)
{
    $current = Get_Node($location, $id_node);
    if (!empty($current['error'])) {
        return $current;
    }
    $node = json_decode($current['body'], true);
    if (isset($node['api_port'])) {
        $data += ['api_port' => $node['api_port']];
    }
    $response = marzbanRequest($location, 'PUT', 'node/' . rawurlencode((string) $id_node), $data);
    if (!empty($response['error'])) {
        return $response;
    }
    $result = json_decode($response['body'] ?? '', true);
    if (!isset($result['id']) || (string) $result['id'] !== (string) $id_node || !empty($result['detail'])) {
        return marzbanFailure('invalid_node_response', (int) $response['status']) + ['outcome_unknown' => true];
    }
    return $result;
}

function reconnect_node($location, $id_node)
{
    return marzbanRequest($location, 'POST', 'node/' . rawurlencode((string) $id_node) . '/reconnect');
}

function get_list_update($location, $username)
{
    return marzbanRequest($location, 'GET', 'user/' . rawurlencode($username) . '/sub_update?offset=0&limit=1');
}
