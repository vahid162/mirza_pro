<?php
ini_set('error_log', 'error_log');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/panels/bootstrap.php';
require_once __DIR__ . '/db/automatic_removal.php';

class ManagePanel
{
    public $pdo, $domainhosts, $name_panel;
    function splitWireguardLinks($panel, $result)
    {
        if (!is_array($result) || ($panel['type'] != "x-ui_single" && !($panel['type'] == "marzban" && $panel['version_panel'] == "1"))) {
            return $result;
        }
        $isWireguard = fn($link) => is_string($link) && stripos(trim($link), 'wireguard://') === 0;
        $result['wireguard'] = [];
        foreach (['configs', 'links'] as $key) {
            if (is_array($result[$key] ?? null)) {
                $result['wireguard'] = array_values(array_unique(array_merge($result['wireguard'], array_filter($result[$key], $isWireguard))));
                $result[$key] = array_values(array_filter($result[$key], fn($link) => !$isWireguard($link)));
            }
        }
        return $result;
    }
    public static function hasDelivery(array $panel, mixed $result): bool
    {
        if (($result['status'] ?? '') !== 'successful' || !empty($result['outcome_unknown'])) {
            return false;
        }
        $subscription = ($panel['sublink'] ?? '') === 'onsublink';
        $configs = ($panel['config'] ?? '') === 'onconfig';
        if ($subscription && (!is_string($result['subscription_url'] ?? null)
            || !preg_match('~^https?://[^/\s]+~i', $result['subscription_url']))) {
            return false;
        }
        foreach (['configs', 'wireguard'] as $field) {
            if ($field === 'configs' && !$configs) continue;
            $links = $field === 'wireguard' ? ($result[$field] ?? []) : ($result[$field] ?? null);
            if (!is_array($links)) return false;
            foreach ($links as $link) {
                if (!is_string($link) || trim($link) === '') return false;
            }
        }
        return $subscription || ($configs && !empty($result['configs'])) || !empty($result['wireguard']);
    }
    function createUser($name_panel, $code_product, $usernameC, array $Data_Config)
    {
        $Output = [];
        global $pdo, $domainhosts, $textbotlang;
        if (strlen($usernameC) < 3) {
            return array(
                "status" => "Unsuccessful",
                "msg" => "Username must be at least 3 characters long."
            );
        }
        // input time expire timestep use $Data_Config
        // input data_limit byte use $Data_Config
        // input username use $Data_Config
        // input from_id use $Data_Config
        // input type config use $Data_Config
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if ($Get_Data_Panel == false) {
            $Output['status'] = 'Unsuccessful';
            $Output['msg'] = 'Panel Not Found';
            return $Output;
        }
        if ($Get_Data_Panel['subvip'] == "onsubvip") {
            $invoice = select("invoice", "*", "username", $usernameC, "select");
        } else {
            $invoice = false;
        }
        if (!in_array($code_product, ["usertest", $textbotlang['users']['customSellVolume']['btnVolume'], "customvolume"])) {

            $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :name_panel OR Location = '/all')  AND code_product = :code_product");
            $stmt->bindParam(':name_panel', $name_panel);
            $stmt->bindParam(':code_product', $code_product);
            $stmt->execute();
            $Get_Data_Product = $stmt->fetch(PDO::FETCH_ASSOC);
        } else {
            if ($code_product == "usertest") {
                $Get_Data_Product['name_product'] = "usertest";
            } else {
                $Get_Data_Product['name_product'] = false;
            }
            $Get_Data_Product['data_limit_reset'] = "no_reset";
        }
        // A running service must retain its old deadline instead of a fresh trial period.
        if (($Data_Config['type'] ?? '') === 'location_transfer') {
            $Get_Data_Panel['on_hold_test'] = '0';
        }
        $expire = $Data_Config['expire'];
        $data_limit = $Data_Config['data_limit'];
        $note = "{$Data_Config['from_id']} | {$Data_Config['username']} | {$Data_Config['type']}";
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->create(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $this->splitWireguardLinks($Get_Data_Panel, $result);
        }
        $Output['status'] = 'Unsuccessful';
        $Output['msg'] = 'Panel Not Found';
        return $Output;
    }
    function DataUser($name_panel, $username)
    {
        $Output = array();
        global $pdo, $domainhosts;
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if (!$Get_Data_Panel || !is_array($Get_Data_Panel)) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => 'Panel Not Found'
            );
        }
        if (isset($Get_Data_Panel['subvip']) && $Get_Data_Panel['subvip'] == "onsubvip") {
            $invoice = select("invoice", "*", "username", $username, "select");
        } else {
            $invoice = false;
        }
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->read(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $this->splitWireguardLinks($Get_Data_Panel, $result);
        }
        $Output = array(
            'status' => 'Unsuccessful',
            'msg' => 'Panel Not Found'
        );
        return $Output;
    }
    function Revoke_sub($name_panel, $username)
    {
        $Output = array();
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if (empty($Get_Data_Panel['type'])) {
            return ['status' => 'Unsuccessful', 'msg' => 'Panel Not Found'];
        }
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->revokeSub(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $this->splitWireguardLinks($Get_Data_Panel, $result);
        }
        $Output = array(
            'status' => 'Unsuccessful',
            'msg' => 'Panel Not Found'
        );
        return $Output;
    }
    function RemoveUser($name_panel, $username)
    {
        $Output = array();
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if (empty($Get_Data_Panel['type'])) {
            return ['status' => 'Unsuccessful', 'msg' => 'Panel Not Found'];
        }
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->remove(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }
        $Output = array(
            'status' => 'Unsuccessful',
            'msg' => 'Panel Not Found'
        );
        return $Output;
    }
    function Modifyuser($username, $name_panel, $config = array())
    {
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if (empty($Get_Data_Panel['type'])) {
            return ['status' => false, 'msg' => 'Panel Not Found'];
        }
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->modify(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }
    }
    function Change_status($username, $name_panel)
    {
        $DataUserOut = $this->DataUser($name_panel, $username);
        $Get_Data_Panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if (empty($Get_Data_Panel['type'])) {
            return ['status' => 'Unsuccessful', 'msg' => 'Panel Not Found'];
        }
        if ($DataUserOut['status'] == "Unsuccessful") {
            return array(
                'status' => 'Unsuccessful',
                'msg' => $DataUserOut['msg']
            );
        }
        if (!in_array($DataUserOut['status'], ["active", "disabled"])) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => "status invalid"
            );
        }
        $driver = PanelRegistry::driver($Get_Data_Panel['type'], $this);
        if ($driver !== null && ($result = $driver->changeStatus(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }

        return ['status' => 'Unsuccessful', 'msg' => 'Unsupported status change'];
    }
    function ResetUserDataUsage($username, $name_panel)
    {
        $panel = select("marzban_panel", "*", "name_panel", $name_panel, "select");
        if ($panel == false) {
            return array(
                'status' => false,
                'msg' => 'data not found'
            );
        }
        $driver = PanelRegistry::driver($panel['type'], $this);
        if ($driver !== null && ($result = $driver->resetUsage(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $result;
        }
    }
    private function finishServiceChange($result, $panel, $invoice, $flags, bool $reset)
    {
        if (!is_array($result)) return ['status'=>false, 'outcome_unknown'=>true, 'msg'=>'Invalid response'];
        if (!in_array($result['status'] ?? null, [true,'successful'], true) || !empty($result['outcome_unknown'])) {
            $result['outcome_unknown'] = $reset || !empty($result['outcome_unknown']) || !in_array($result['status'] ?? null, [false, 'Unsuccessful'], true);
            $result['status'] = false;
            $result['msg'] ??= 'Service change unsuccessful';
            return $result;
        }
        $result['status'] = true;
        if (!$invoice) return $result;
        global $pdo;
        $info = $panel['type']==='WGDashboard' ? '' : ',user_info=NULL';
        $s = $pdo->prepare("UPDATE invoice SET notifctions=?,uuid=NULL,Status='active'$info WHERE id_invoice=? AND username=? AND Service_location=? AND Status NOT IN ('processing','review')");
        $s->execute([$flags,$invoice['id_invoice'],$invoice['username'],$panel['name_panel']]);
        clearSelectCache('invoice');
        return $result;
    }
    function extend($Method_extend, $new_limit, $time_day, $username, $code_product, $name_panel)
    {
        global $pdo;
        $args = func_get_args();
        return mirzaServiceMutation($pdo, $username, fn() => $this->applyExtension(...$args),
            ['status' => false, 'msg' => 'Service busy']);
    }
    private function applyExtension($Method_extend, $new_limit, $time_day, $username, $code_product, $name_panel)
    {
        $panel = select("marzban_panel", "*", "code_panel", $name_panel, "select");
        $product = select("product", "*", "code_product", $code_product, "select");
        $invoice = select("invoice", "*", "username", $username, "select");
        if ($code_product == "custom_volume")
            $product = true;
        if (in_array($invoice['Status'] ?? null, ['processing', 'review', 'removeTime', 'removevolume'], true)
            || ($invoice && ($invoice['Service_location'] ?? '') !== ($panel['name_panel'] ?? null)) || $panel == false || $product == false) {
            return array(
                'status' => false,
                'msg' => 'data not found'
            );
        }
        $data_user = $this->DataUser($panel['name_panel'], $username);
        if ($data_user['status'] == "Unsuccessful") {
            return array(
                'status' => false,
                'msg' => $data_user['msg']
            );
        }
        $notifctions = json_encode(array(
            'volume' => false,
            'time' => false,
        ));
        $data_limit_old = $data_user['data_limit'];
        $time_old = $data_user['expire'];
        $time_old_raw = $time_old; // real expiry, before it is clamped to "now" below
        $time_old = time() - $time_old > 0 ? time() : $time_old;
        $data_limit_new = $new_limit == 0 ? 0 : $new_limit * pow(1024, 3);
        $data_limit_new_add = $new_limit == 0 ? 0 : $data_limit_old + ($new_limit * pow(1024, 3));
        $time_new = $time_day == 0 ? 0 : time() + $time_day * 86400;
        $time_old = $time_old == 0 ? time() : $time_old;
        $time_new_add = $time_day == 0 ? 0 : $time_old + ($time_day * 86400);
        //inboud and proxies 
        $inbound_id = isset($panel['inboundid']) ? $panel['inboundid'] : 1;
        $inbounds = is_string($panel['inbounds']) ? json_decode($panel['inbounds']) : "{}";
        $inbounds = isset($product['inbounds']) ? json_decode($product['inbounds']) : $inbounds;
        $Method_extend = extendMethodKey($Method_extend);
        if ($Method_extend == "smartRenew") {
            // Renewed before the period ended: carry over the remaining volume and time.
            // Renewed after it ended: start completely fresh.
            $alreadyExpired = intval($time_old_raw) > 0 && intval($time_old_raw) < time();
            $Method_extend = $alreadyExpired ? "resetVolumeTime" : "addTimeConvertVolume";
        }
        if ($Method_extend == "resetVolumeTime") {
            $reset = $this->ResetUserDataUsage($username, $panel['name_panel']);
            if ($reset['status'] == false) {
                return array(
                    'status' => false,
                    'outcome_unknown' => !empty($reset['outcome_unknown']),
                    'msg' => $reset['msg'] ?? 'reset failed'
                );
            }
        } elseif ($Method_extend == "addTimeVolumeNextMonth") {
            $data_limit_new = $data_limit_new_add;
            $time_new = $time_new_add;
        } elseif ($Method_extend == "resetTimeAddVolume") {
            $data_limit_new = $data_limit_new_add;
        } elseif ($Method_extend == "resetVolumeAddTime") {
            $reset = $this->ResetUserDataUsage($username, $panel['name_panel']);
            if ($reset['status'] == false) {
                return array(
                    'status' => false,
                    'outcome_unknown' => !empty($reset['outcome_unknown']),
                    'msg' => $reset['msg'] ?? 'reset failed'
                );
            }
            $time_new = $time_new_add;
        } elseif ($Method_extend == "addTimeConvertVolume") {
            $reset = $this->ResetUserDataUsage($username, $panel['name_panel']);
            if ($reset['status'] == false) {
                return array(
                    'status' => false,
                    'outcome_unknown' => !empty($reset['outcome_unknown']),
                    'msg' => $reset['msg'] ?? 'reset failed'
                );
            }
            $time_new = $time_new_add;
            $data_limit_last = $data_user['data_limit'] - $data_user['used_traffic'];
            $data_limit_last = $data_limit_last < 0 ? 0 : $data_limit_last;
            // an unlimited plan (0) must stay unlimited, so the leftover volume is only carried over for limited plans
            if ($data_limit_new != 0) {
                $data_limit_new = $data_limit_new + $data_limit_last;
            }
        }
        $driver = PanelRegistry::driver($panel['type'], $this);
        if ($driver !== null && ($result = $driver->extendService(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $this->finishServiceChange($result, $panel, $invoice, $notifctions, isset($reset));
        }
        return ['status'=>false, 'msg'=>'Unsupported service operation', 'outcome_unknown'=>isset($reset)];
    }
    function extra_volume($username_account, $code_panel, $limit_volume_new)
    {
        global $pdo;
        $args = func_get_args();
        return mirzaServiceMutation($pdo, $username_account, fn() => $this->applyExtraVolume(...$args),
            ['status' => false, 'msg' => 'Service busy']);
    }
    private function applyExtraVolume($username_account, $code_panel, $limit_volume_new)
    {
        $panel = select("marzban_panel", "*", "code_panel", $code_panel, "select");
        $invoice = select("invoice", "*", "username", $username_account, "select");
        if (in_array($invoice['Status'] ?? null, ['processing', 'review', 'removeTime', 'removevolume'], true)
            || ($invoice && ($invoice['Service_location'] ?? '') !== ($panel['name_panel'] ?? null)) || $panel == false) {
            return array(
                'status' => false,
                'msg' => 'data not found'
            );
        }
        $notif_value = json_decode($invoice['notifctions'] ?? '{}', true);
        $notifctions = json_encode(array(
            'volume' => false,
            'time' => $notif_value['time'] ?? false,
        ));
        $user_info = $this->DataUser($panel['name_panel'], $username_account);
        if ($user_info['status'] == "Unsuccessful") {
            return array(
                'status' => false,
                'msg' => $user_info['msg']
            );
        }
        $old_limit_volume = $user_info['data_limit'];
        $new_limit = $limit_volume_new == 0 ? 0 : ($limit_volume_new * pow(1024, 3)) + $old_limit_volume;
        $inbound_id = isset($panel['inboundid']) ? $panel['inboundid'] : 1;
        $inbounds = is_string($panel['inbounds']) ? json_decode($panel['inbounds']) : "{}";
        $driver = PanelRegistry::driver($panel['type'], $this);
        if ($driver !== null && ($result = $driver->extraVolume(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $this->finishServiceChange($result, $panel, $invoice, $notifctions, false);
        }
        return ['status'=>false, 'msg'=>'Unsupported service operation', 'outcome_unknown'=>false];
    }
    function extra_time($username_account, $code_panel, $limit_time_new)
    {
        global $pdo;
        $args = func_get_args();
        return mirzaServiceMutation($pdo, $username_account, fn() => $this->applyExtraTime(...$args),
            ['status' => false, 'msg' => 'Service busy']);
    }
    private function applyExtraTime($username_account, $code_panel, $limit_time_new)
    {
        $panel = select("marzban_panel", "*", "code_panel", $code_panel, "select");
        $invoice = select("invoice", "*", "username", $username_account, "select");
        if (in_array($invoice['Status'] ?? null, ['processing', 'review', 'removeTime', 'removevolume'], true)
            || ($invoice && ($invoice['Service_location'] ?? '') !== ($panel['name_panel'] ?? null)) || $panel == false) {
            return array(
                'status' => false,
                'msg' => 'data not found'
            );
        }
        $notif_value = json_decode($invoice['notifctions'] ?? '{}', true);
        $notifctions = json_encode(array(
            'volume' => $notif_value['volume'] ?? false,
            'time' => false,
        ));
        $user_info = $this->DataUser($panel['name_panel'], $username_account);
        if ($user_info['status'] == "Unsuccessful") {
            return array(
                'status' => false,
                'msg' => $user_info['msg']
            );
        }
        $old_limit_time = $user_info['expire'];
        $old_limit_time = time() - $old_limit_time > 0 ? time() : $old_limit_time;
        $new_limit = $limit_time_new == 0 ? 0 : $limit_time_new * 86400 + $old_limit_time;
        $inbound_id = isset($panel['inboundid']) ? $panel['inboundid'] : 1;
        $inbounds = is_string($panel['inbounds']) ? json_decode($panel['inbounds']) : "{}";
        $driver = PanelRegistry::driver($panel['type'], $this);
        if ($driver !== null && ($result = $driver->extraTime(get_defined_vars())) !== BasePanelDriver::UNSUPPORTED) {
            return $this->finishServiceChange($result, $panel, $invoice, $notifctions, false);
        }
        return ['status'=>false, 'msg'=>'Unsupported service operation', 'outcome_unknown'=>false];
    }
}

/**
 * Transfer a single invoice. Panel calls never run inside a database transaction.
 * A pending service_other row is the recovery record if a worker stops mid-transfer.
 */
final class LocationTransfer
{
    private static function endpoint(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)) {
            return null;
        }
        $port = $parts['port'] ?? null;
        $suffix = in_array($port, [null, 80, 443], true) ? '' : ':' . $port;
        return strtolower(rtrim($parts['host'], '.')) . $suffix . rtrim($parts['path'] ?? '', '/');
    }

    public static function enabled(mixed $panel): bool
    {
        return ($panel['status'] ?? '') === 'active' && ($panel['changeloc'] ?? '') === 'onchangeloc'
            && !empty($panel['name_panel']) && !empty($panel['code_panel']) && !empty($panel['type'])
            // Manual stock and WGDashboard mutate records by username during creation.
            && !in_array($panel['type'], ['Manualsale', 'WGDashboard', 'ibsng', 'mikrotik'], true)
            && self::endpoint($panel['url_panel'] ?? '') !== null;
    }

    public static function remaining(array $setting, array $user): array
    {
        if ((int) ($setting['statuslimitchangeloc'] ?? 0) !== 1) {
            return ['all' => null, 'free' => 0];
        }
        $limits = json_decode($setting['limitnumber'] ?? '', true);
        $used = max(0, (int) ($user['limitchangeloc'] ?? 0));
        $all = max(0, (int) ($limits['all'] ?? 0) - $used);
        return ['all' => $all, 'free' => min($all, max(0, (int) ($limits['free'] ?? 0) - $used))];
    }

    public static function quote(array $setting, array $user, array $invoice, mixed $source, mixed $target): ?array
    {
        global $pdo;
        $limits = self::remaining($setting, $user);
        // Older installations store NULL instead of the current zero default.
        $rate = $target['priceChangeloc'] ?? 0;
        if (!self::enabled($source) || !self::enabled($target) || $limits['all'] === 0
            || !invoiceBelongsToUser($invoice, $user['id']) || empty($invoice['username'])
            || !in_array($invoice['Status'], ['active', 'sendedwarn', 'send_on_hold'], true)
            || $invoice['Service_location'] !== $source['name_panel']
            || $source['code_panel'] === $target['code_panel'] || $source['name_panel'] === $target['name_panel']
            || self::endpoint($source['url_panel']) === self::endpoint($target['url_panel'])
            || !in_array($target['agent'] ?? '', ['all', $user['agent']], true)
            || !is_numeric($rate) || $rate < 0 || $rate > PHP_INT_MAX / 100) {
            return null;
        }
        $hidden = empty($target['hide_user']) ? [] : json_decode($target['hide_user'], true);
        if (!is_array($hidden) || in_array($user['id'], $hidden)) {
            return null;
        }
        if (is_numeric($target['limit_panel'] ?? null)) {
            $count = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE Service_location = ?
                AND Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')");
            $count->execute([$target['name_panel']]);
            if ($count->fetchColumn() >= (int) $target['limit_panel']) return null;
        }
        $discount = max(0, min(100, (int) ($user['pricediscount'] ?? 0)));
        $fee = $limits['free'] > 0 ? 0 : (int) round($rate * (100 - $discount) / 100);
        return [
            'invoice' => $invoice['id_invoice'],
            'old' => $source['code_panel'],
            'new' => $target['code_panel'],
            'fee' => $fee,
            'binding' => hash('sha256', json_encode([$invoice['username'], $source['name_panel'], $source['url_panel'],
                $target['name_panel'], $target['url_panel'], $source['type'], $target['type']], JSON_THROW_ON_ERROR)),
        ];
    }

    private static function validAccount(mixed $account, string $username): bool
    {
        if (!is_array($account) || ($account['status'] ?? '') !== 'active' || ($account['username'] ?? '') !== $username
            || !empty($account['outcome_unknown'])) return false;
        foreach (['used_traffic', 'data_limit', 'expire'] as $field) {
            if (!array_key_exists($field, $account)) return false;
            $value = $account[$field];
            if ($field !== 'used_traffic' && $value === null) continue;
            if (!is_numeric($value) || $value < 0 || $value >= PHP_INT_MAX || (int) $value != $value) return false;
        }
        // A one-time quota cannot reproduce recurring resets. Only unlimited plans can omit the policy.
        $reset = $account['data_limit_reset'] ?? ($account['data_limit'] ? null : 'no_reset');
        if ($reset !== 'no_reset') return false;
        return (!$account['expire'] || $account['expire'] > time())
            && (!$account['data_limit'] || $account['data_limit'] > $account['used_traffic']);
    }

    private static function refund(int $id, array $user, int $fee, bool $review): string
    {
        global $pdo;
        try {
            $pdo->beginTransaction();
            $failed = $pdo->prepare("UPDATE service_other SET status='failed', output=?
                WHERE id=? AND id_user=? AND type='location_transfer' AND status='pending'");
            $failed->execute([$review ? 'destination_review' : 'create_failed', $id, $user['id']]);
            if ($failed->rowCount() !== 1) throw new RuntimeException();
            if ($fee > 0) {
                $credit = $pdo->prepare('UPDATE user SET Balance = Balance + ? WHERE id = ?');
                $credit->execute([$fee, $user['id']]);
                if ($credit->rowCount() !== 1) throw new RuntimeException();
            }
            $pdo->commit();
            clearSelectCache('user');
            return $review ? 'destination_review' : 'create_failed';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return 'payment_review';
        }
    }

    public static function move(ManagePanel $manager, array $user, array $invoice, array $source, array $target,
        array $account, int $fee, string $telegramName): array
    {
        global $pdo;
        $name = $invoice['username'];
        if (!self::validAccount($account, $name)) return ['error' => 'invalid_source'];
        // These drivers do not expose the reset policy on readback.
        if ($account['data_limit'] && in_array($target['type'], ['marzneshin', 'hiddify'], true)) {
            return ['error' => 'invalid_target'];
        }
        $remaining = $account['data_limit'] ? (int) $account['data_limit'] - (int) $account['used_traffic'] : 0;
        $data = ['expire' => (int) $account['expire'], 'data_limit' => $remaining,
            'from_id' => $user['id'], 'username' => $telegramName, 'type' => 'location_transfer'];
        $value = json_encode([
            'id_invoice' => $invoice['id_invoice'], 'old_panel' => $source['code_panel'], 'new_panel' => $target['code_panel'],
            'volume' => $account['data_limit'], 'used_traffic' => $account['used_traffic'], 'expire' => $account['expire'],
            'stateus' => $account['status'], 'fee' => $fee,
        ], JSON_THROW_ON_ERROR);

        // Atomically consume the exact confirmation, reserve funds and record the operation.
        try {
            $pdo->beginTransaction();
            $claim = $pdo->prepare("UPDATE user SET Processing_value_one='0'
                WHERE id=? AND Processing_value=? AND Processing_value_one=?");
            $claim->execute([$user['id'], $invoice['id_invoice'], $user['Processing_value_one']]);
            if ($claim->rowCount() !== 1) {
                $pdo->rollBack();
                return ['error' => 'stale'];
            }
            $pending = $pdo->prepare("SELECT id FROM service_other WHERE id_user=? AND username=?
                AND ((type='location_transfer' AND (status='pending' OR output='destination_review'))
                OR (type='change_location' AND output='source_cleanup_pending')
                OR (type IN ('extend_user','extra_user','extra_time_user') AND status IN ('processing','review'))) LIMIT 1");
            $pending->execute([$user['id'], $name]);
            if ($existing = $pending->fetchColumn()) {
                $pdo->rollBack();
                return ['error' => 'review_pending', 'id' => $existing];
            }
            if (!deductBalance($user, $fee)) {
                $pdo->rollBack();
                return ['error' => 'balance'];
            }
            $insert = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, status, output)
                VALUES (?, ?, ?, 'location_transfer', ?, '0', 'pending', 'destination_pending')");
            $insert->execute([$user['id'], $name, $value, date('Y/m/d H:i:s')]);
            $id = (int) $pdo->lastInsertId();
            if ($id < 1) throw new RuntimeException();
            $pdo->commit();
            clearSelectCache('user');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return ['error' => 'reservation_failed', 'id' => $id ?? 0];
        }

        $review = true;
        try {
            $created = $manager->createUser($target['name_panel'], 'usertest', $name, $data);
            if (($created['username'] ?? '') !== $name || !ManagePanel::hasDelivery($target, $created)) {
                $review = ($created['status'] ?? '') !== 'Unsuccessful' || !empty($created['outcome_unknown']);
                throw new RuntimeException();
            }
            $verified = $manager->DataUser($target['name_panel'], $name);
            if (!self::validAccount($verified, $name) || (int) $verified['data_limit'] !== $remaining
                || (int) $verified['used_traffic'] !== 0 || (int) $verified['expire'] !== $data['expire']) {
                throw new RuntimeException();
            }
            // Renewal or a quota change during provisioning invalidates the destination.
            $current = $manager->DataUser($source['name_panel'], $name);
            if (!self::validAccount($current, $name) || (int) $current['expire'] !== $data['expire']
                || (int) $current['data_limit'] !== (int) $account['data_limit']
                || ($remaining && (int) $current['used_traffic'] !== (int) $account['used_traffic'])) {
                throw new RuntimeException();
            }

            // The invoice and history become visible together. A failed switch keeps the source.
            $pdo->beginTransaction();
            $fields = 'Service_location=?';
            $params = [$target['name_panel']];
            if (array_key_exists('inboundid', $invoice) && isset($target['inboundid'])) {
                $fields .= ', inboundid=?';
                $params[] = $target['inboundid'];
            }
            $switch = $pdo->prepare("UPDATE invoice SET $fields
                WHERE id_invoice=? AND id_user=? AND username=? AND Service_location=? AND Status=?");
            $switch->execute([...$params, $invoice['id_invoice'], $user['id'], $name, $source['name_panel'], $invoice['Status']]);
            if ($switch->rowCount() !== 1) throw new RuntimeException();
            $count = $pdo->prepare("UPDATE user SET limitchangeloc=COALESCE(NULLIF(limitchangeloc, ''), 0)+1 WHERE id=?");
            $count->execute([$user['id']]);
            if ($count->rowCount() !== 1) throw new RuntimeException();
            $paid = $pdo->prepare("UPDATE service_other SET type='change_location', status='paid', price=?, output='source_cleanup_pending'
                WHERE id=? AND type='location_transfer' AND status='pending'");
            $paid->execute([$fee, $id]);
            if ($paid->rowCount() !== 1) throw new RuntimeException();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return ['error' => self::refund($id, $user, $fee, $review), 'id' => $id];
        }
        clearSelectCache('invoice');
        clearSelectCache('user');

        // Never replay an ambiguous remove. A durable marker survives failure or interruption.
        $clean = false;
        try {
            $removed = $manager->RemoveUser($source['name_panel'], $name);
            if (($removed['status'] ?? '') === 'successful' && empty($removed['outcome_unknown'])) {
                $done = $pdo->prepare("UPDATE service_other SET output='' WHERE id=? AND output='source_cleanup_pending'");
                $done->execute([$id]);
                $clean = $done->rowCount() === 1;
            }
        } catch (Throwable $e) {
            // The caller reports the order id, never panel responses or credentials.
        }
        return ['id' => $id, 'created' => $created, 'remaining' => $remaining, 'cleanup_pending' => !$clean];
    }
}
