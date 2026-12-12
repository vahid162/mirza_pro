<?php

class MarzbanPanelDriver extends BasePanelDriver
{
    private function failure(array $response, bool $boolean = false, bool $write = false): array
    {
        $error = ['status' => $boolean ? false : 'Unsuccessful',
            'msg' => $response['msg'] ?? $response['error'] ?? 'invalid_panel_response'];
        if (!empty($response['outcome_unknown']) || ($write && empty($response['error']))) {
            $error['outcome_unknown'] = true;
        }
        return $error;
    }

    private function validUser($user, $username): bool
    {
        return is_array($user) && !empty($user['username']) && $user['username'] === $username
            && empty($user['detail']) && empty($user['error']) && ($user['success'] ?? true) === true
            && (!isset($user['status']) || (is_string($user['status']) &&
                !in_array(strtolower($user['status']), ['unsuccessful', 'error', 'failed'], true)));
    }

    private function subscription(array $data, array $panel): ?array
    {
        if (!is_string($data['subscription_url'] ?? null)) {
            return null;
        }
        $url = absoluteSubscriptionUrl($data['subscription_url'], $panel['url_panel']);
        if (!marzbanValidUrl($url)) {
            return null;
        }
        $links = $data['links'] ?? null;
        if ($panel['version_panel'] == '1') {
            if ($links === null) {
                // Subscription downloads do not need panel credentials.
                $request = new CurlRequest(rtrim($url, '/') . '/links', true);
                $response = $request->get();
                if (marzbanTransportError($response) !== null) {
                    return null;
                }
                $links = $response['body'] ?? null;
            }
            if (is_string($links)) {
                if (isBase64($links)) {
                    $links = base64_decode($links, true);
                }
                $links = preg_split('/\R/', trim($links), -1, PREG_SPLIT_NO_EMPTY);
            }
        }
        if (!is_array($links) || !array_is_list($links)) {
            return null;
        }
        foreach ($links as $link) {
            if (!is_string($link)) {
                return null;
            }
        }
        return ['subscription_url' => $url, 'links' => $links];
    }

    public function create(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $product = $vars['Get_Data_Product'];
        $username = $vars['usernameC'];
        if (!is_array($product)) {
            return $this->failure(['error' => 'product_not_found']);
        }
        $response = adduser($panel['name_panel'], $vars['data_limit'], $username, $vars['expire'],
            $vars['note'], $product['data_limit_reset'] ?? 'no_reset', $product['name_product'] ?? false,
            ($vars['Data_Config']['type'] ?? '') === 'location_transfer');
        $data = json_decode($response['body'] ?? '', true);
        if (!empty($response['error']) || !$this->validUser($data, $username)) {
            return $this->failure($response, false, true);
        }
        $subscription = $this->subscription($data, $panel);
        if (!$subscription) {
            return $this->failure($response, false, true);
        }
        $url = $subscription['subscription_url'];
        if (!empty($vars['invoice']['id_invoice'])) {
            $url = "https://{$vars['domainhosts']}/sub/{$vars['invoice']['id_invoice']}";
        }
        return ['status' => 'successful', 'username' => $username,
            'subscription_url' => $url, 'configs' => $subscription['links']];
    }

    public function read(array $vars)
    {
        $username = $vars['username'];
        $panel = $vars['Get_Data_Panel'];
        $response = getuser($username, $panel['name_panel']);
        $user = json_decode($response['body'] ?? '', true);
        if (!empty($response['error']) || !$this->validUser($user, $username)
            || !is_string($user['status'] ?? null) || $user['status'] === '') {
            return $this->failure($response);
        }
        foreach (['data_limit', 'used_traffic'] as $field) {
            if (!array_key_exists($field, $user) || ($user[$field] !== null &&
                (!is_numeric($user[$field]) || !is_finite((float) $user[$field]) || $user[$field] < 0))) {
                return $this->failure($response);
            }
        }
        if (!array_key_exists('expire', $user)) {
            return $this->failure($response);
        }
        $expire = $user['expire'];
        if ($panel['version_panel'] == '1' && is_string($expire) && !is_numeric($expire)) {
            $expire = strtotime($expire);
        }
        if ($expire !== null && (!is_numeric($expire) || !is_finite((float) $expire))) {
            return $this->failure($response);
        }
        $subscription = $this->subscription($user, $panel);
        if (!$subscription) {
            return $this->failure($response);
        }
        if ($panel['version_panel'] == '1') {
            $user['proxies'] = $user['proxy_settings'] ?? null;
            // Last client metadata is optional. Its failure must not invalidate a known user.
            $history = get_list_update($panel['name_panel'], $username);
            $latest = json_decode($history['body'] ?? '', true)['updates'][0] ?? null;
            $user['sub_updated_at'] = $latest['created_at'] ?? $user['sub_updated_at'] ?? null;
            $user['sub_last_user_agent'] = $latest['user_agent'] ?? $user['sub_last_user_agent'] ?? null;
        }
        if (!empty($vars['invoice']['id_invoice'])) {
            $subscription['subscription_url'] = "https://{$vars['domainhosts']}/sub/{$vars['invoice']['id_invoice']}";
        }
        return $subscription + [
            'status' => $user['status'],
            'username' => $username,
            'data_limit' => $user['data_limit'],
            'expire' => $expire,
            'online_at' => $user['online_at'] ?? null,
            'used_traffic' => $user['used_traffic'],
            'sub_updated_at' => $user['sub_updated_at'] ?? null,
            'sub_last_user_agent' => $user['sub_last_user_agent'] ?? null,
            'uuid' => $user['proxies'] ?? null,
            'data_limit_reset' => $user['data_limit_reset_strategy'] ?? null,
        ];
    }

    public function revokeSub(array $vars)
    {
        $username = $vars['username'];
        $response = revoke_sub($username, $vars['name_panel']);
        $body = json_decode($response['body'] ?? '', true);
        if (!empty($response['error']) || ($response['status'] !== 204 && !$this->validUser($body, $username))) {
            return $this->failure($response, false, true);
        }
        $current = $this->DataUser($vars['name_panel'], $username);
        if (!$this->validUser($current, $username) || empty($current['status']) ||
            $current['status'] === 'Unsuccessful' || !is_array($current['links'] ?? null)
            || !marzbanValidUrl($current['subscription_url'] ?? null)) {
            return $this->failure(['error' => 'subscription_refresh_failed', 'outcome_unknown' => true]);
        }
        return ['status' => 'successful', 'configs' => array_merge($current['links'], $current['wireguard'] ?? []),
            'subscription_url' => $current['subscription_url']];
    }

    public function remove(array $vars)
    {
        $response = removeuser($vars['Get_Data_Panel']['name_panel'], $vars['username']);
        $body = json_decode($response['body'] ?? '', true);
        if (!empty($response['error']) || ($response['status'] !== 204 && ($body['detail'] ?? '') !== 'User successfully deleted')) {
            return $this->failure($response, false, true);
        }
        return ['status' => 'successful', 'username' => $vars['username']];
    }

    public function modify(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = $vars['username'];
        $name = $vars['name_panel'];
        $config = $vars['config'];
        if ($panel['version_panel'] == '1') {
            $response = getuser($username, $name);
            $current = json_decode($response['body'] ?? '', true);
            if (!empty($response['error']) || !is_array($current['proxy_settings'] ?? null)) {
                return $this->failure($response, true);
            }
            $config['proxy_settings'] = (object) $current['proxy_settings'];
        }
        $response = Modifyuser($name, $username, $config);
        $body = json_decode($response['body'] ?? '', true);
        if (!empty($response['error']) || (!$this->validUser($body, $username) && $response['status'] !== 204)) {
            return $this->failure($response, true, true);
        }
        if (isset($config['status'], $body['status']) && $config['status'] !== $body['status']) {
            return $this->failure($response, true, true);
        }
        return ['status' => true, 'data' => $response];
    }

    public function changeStatus(array $vars)
    {
        $status = $vars['DataUserOut']['status'] === 'active' ? 'disabled' : 'active';
        $result = $this->Modifyuser($vars['username'], $vars['name_panel'], ['status' => $status]);
        if (($result['status'] ?? null) !== true) {
            return $this->failure($result ?? []);
        }
        return ['status' => 'successful', 'msg' => null];
    }

    public function resetUsage(array $vars)
    {
        $response = ResetUserDataUsage($vars['username'], $vars['panel']['name_panel']);
        $body = json_decode($response['body'] ?? '', true);
        if (!empty($response['error']) || ($response['status'] !== 204 && !$this->validUser($body, $vars['username']))) {
            return $this->failure($response, true, true);
        }
        return ['status' => true, 'msg' => 'successful'];
    }

    public function extendService(array $vars)
    {
        $data_limit_new = $vars['data_limit_new'];
        $time_new = $vars['time_new'];
        $inbounds = $vars['inbounds'];
        $invoice = $vars['invoice'];
        $username = $vars['username'];
        $panel = $vars['panel'];
        $data = array(
            'data_limit' => $data_limit_new,
            'expire' => $time_new,
            'inbounds' => $inbounds,
        );
        if ($invoice != false && $invoice['uuid'] != null) {
            $data['proxies'] = json_decode($invoice['uuid'], true);
        }
        return $this->Modifyuser($username, $panel['name_panel'], $data);
    }

    public function extraVolume(array $vars)
    {
        $new_limit = $vars['new_limit'];
        $inbounds = $vars['inbounds'];
        $invoice = $vars['invoice'];
        $username_account = $vars['username_account'];
        $panel = $vars['panel'];
        $data = array(
            'data_limit' => $new_limit,
            'inbounds' => $inbounds,
        );
        if ($invoice != false && $invoice['uuid'] != null) {
            $data['proxies'] = json_decode($invoice['uuid'], true);
        }
        return $this->Modifyuser($username_account, $panel['name_panel'], $data);
    }

    public function extraTime(array $vars)
    {
        $new_limit = $vars['new_limit'];
        $inbounds = $vars['inbounds'];
        $invoice = $vars['invoice'];
        $username_account = $vars['username_account'];
        $panel = $vars['panel'];
        $data = array(
            'expire' => $new_limit,
            'inbounds' => $inbounds,
        );
        if ($invoice != false && $invoice['uuid'] != null) {
            $data['proxies'] = json_decode($invoice['uuid'], true);
        }
        return $this->Modifyuser($username_account, $panel['name_panel'], $data);
    }
}
