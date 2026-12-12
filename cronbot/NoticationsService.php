<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../db/notification_delivery.php';
$textbotlang = languagechange();
class ServiceMonitor
{
    private $Panel;
    private NotificationScan $scan;
    private NotificationDelivery $delivery;
    private $setting;
    private $reportCron;
    private $text_Purchased_services;
    private $status_cron;
    const SECONDS_PER_DAY = 86400;
    private $textBotLang;

    public function __construct()
    {
        global $pdo;
        $this->scan = new NotificationScan($pdo);
        $this->delivery = new NotificationDelivery($this->scan);
        $this->Panel = new ManagePanel();
        $this->reportCron = config_get('topic', "reportcron");
        $this->setting = config_all('setting');
        $this->status_cron = json_decode($this->setting['cron_status'] ?? '', true) ?: [];
        $this->textBotLang = languagechange(dirname(__DIR__));
        $this->text_Purchased_services = $this->textBotLang['textbot']['purchasedServices'] ?? '';
    }

    public function RunNotifactions()
    {
        $deadline = hrtime(true) + 25_000_000_000;
        $invoices = $this->scan->due($this->textBotLang['common']['labels']['testServiceName'], time());
        $unavailable = [];
        $failures = 0;
        foreach ($invoices as $invoice) {
            // Bound new work. A network operation already in progress uses its driver timeout.
            if (hrtime(true) >= $deadline) break;
            $panelId = $invoice['monitor_panel'];
            if (isset($unavailable[$panelId])) continue;
            try {
                if (!$this->scan->begin($invoice, time())) continue;
                $name = $invoice['Service_location'];
                $panel = select('marzban_panel', '*', 'name_panel', $name, 'select', ['cache' => false]);
                if (($panel['status'] ?? '') !== 'active' || (string) $panel['id'] !== (string) $panelId) continue;
                $user = select('user', '*', 'id', $invoice['id_user'], 'select', ['cache' => false]);
                if (!$user || !NotificationDelivery::matchesOwner($invoice, $user)) continue;
                $info = $this->Panel->DataUser($name, $invoice['username']);
                if (!$this->validRead($info, $invoice['username'])) {
                    ++$failures;
                    if (in_array($info['msg'] ?? '', ['timeout', 'curl_error', 'tls_verification_failed', 'bad_gateway',
                        'authentication_failed', 'authorization_denied', 'upstream_tls_error'], true)) {
                        $unavailable[$panelId] = true;
                    }
                    continue;
                }
                if (!$this->scan->success($invoice, time())) continue;
                $this->processInvoice($invoice, $panel, $user, $info);
            } catch (Throwable $e) {
                ++$failures;
            }
        }
        if ($failures) error_log('Notification scan incomplete for ' . $failures . ' invoice(s)');
    }

    private function validRead(mixed $info, string $username): bool
    {
        if (!is_array($info) || ($info['username'] ?? '') !== $username || !empty($info['error'])
            || !in_array($info['status'] ?? '', ['active', 'disabled', 'expired', 'limited', 'on_hold'], true)) return false;
        foreach (['data_limit', 'expire', 'used_traffic'] as $field) {
            if (!array_key_exists($field, $info)) return false;
            $value = $info[$field];
            if ($value === null && ($field !== 'used_traffic' || empty($info['data_limit']))) continue;
            if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value >= PHP_INT_MAX) return false;
        }
        return true;
    }

    private function processInvoice(array $invoice, array $panel, array $user, array $info): void
    {
        $username = $invoice['username'];
        $flags = NotificationScan::flags($invoice);
        if (!$flags['volume'] && !empty($this->status_cron['volume'])) {
            $this->checkVolumeThreshold($invoice, $user, $info, $username);
        }
        if (!$flags['time'] && !empty($this->status_cron['day'])) {
            $this->checkTimeExpiration($invoice, $user, $info, $username);
        }
        // Never repeat a previous write whose final outcome could not be established.
        if (!empty($flags['panel_action_review'])) return;
        if (!empty($this->status_cron['remove']) && $this->shouldRemoveService($invoice, $user, $info, $username)) return;
        if (!empty($this->status_cron['remove_volume']) && $this->shouldRemoveServiceـvolume($invoice, $user, $info, $username, $panel)) return;
        if (($panel['inboundstatus'] ?? '') === 'oninbounddisable' && $panel['type'] === 'marzban' && $panel['version_panel'] != '1') {
            $this->active_inbound_expire($invoice, $info, $panel);
        }
    }

    /** Persist the intent before panel writes and change local status only on explicit success. */
    private function panelAction(array $invoice, string $action, callable $operation, array $changes): bool
    {
        $flags = NotificationScan::flags($invoice);
        if (!empty($flags['panel_action_review'])) return false;
        $flags['panel_action_review'] = $action;
        if (!$this->scan->save($invoice, $flags)) return false;
        $result = $operation();
        $success = $action === 'inbound' ? true : 'successful';
        $failure = $action === 'inbound' ? false : 'Unsuccessful';
        $status = $result['status'] ?? null;
        if (!empty($result['outcome_unknown']) || !in_array($status, [$success, $failure], true)) {
            error_log('Notification panel action requires review');
            return false;
        }
        unset($flags['panel_action_review']);
        $saved = $this->scan->save($invoice, $flags, $status === $success ? $changes : []);
        if (!$saved || $status !== $success) error_log('Notification panel action was not confirmed');
        return $saved && $status === $success;
    }

    private function checkVolumeThreshold(&$invoice, $user, $userData, $username)
    {
        $remainingVolume = $userData['data_limit'] - $userData['used_traffic'];
        $volumeWarningThreshold = $this->setting['volumewarn'] * pow(1024, 3);
        $isVolumeWarning = $remainingVolume <= $volumeWarningThreshold && $remainingVolume > 0 && in_array($userData['status'], ['active', 'Unknown']);

        if ($isVolumeWarning) {
            $formattedVolume = formatBytes($remainingVolume);
            $message = $this->textBotLang['users']['notify']['greeting'] .
                sprintf($this->textBotLang['users']['notify']['volumeRemaining'], $username, $formattedVolume) .
                sprintf($this->textBotLang['users']['notify']['volumeActionHint'], $this->text_Purchased_services);
            $reportMessage = $this->textBotLang['users']['notify']['volumeTitle'] .
                sprintf($this->textBotLang['users']['notify']['serviceUsername'], $username) .
                sprintf($this->textBotLang['users']['notify']['serviceStatus'], $userData['status']) .
                sprintf($this->textBotLang['users']['notify']['remainingVolume'], $formattedVolume);
            $state = $this->delivery->deliver('volume', $invoice, $user, $message,
                $this->createExtendServiceKeyboard($invoice['id_invoice']));
            if ($state !== 'sent') return false;
            $this->sendReportNotification($reportMessage);
            return true;
        }
    }
    private function shouldRemoveService($invoice, $user, $userData, $username)
    {
        if (!in_array($userData['status'], ['limited', 'expired'], true)
            || empty($userData['expire']) || $userData['expire'] > time()
            || !ctype_digit((string) ($this->setting['removedayc'] ?? ''))) return false;
        $timeService = $userData['expire'] - time();
        $daysRemaining = intval($timeService / 86400);
        $removalThreshold = intval("-" . $this->setting['removedayc']);
        $result = $daysRemaining <= $removalThreshold;
        $statusText = [
            'active' => $this->textBotLang['users']['status']['active'],
            'limited' => $this->textBotLang['users']['status']['limited'],
            'disabled' => $this->textBotLang['users']['status']['disabled'],
            'expired' => $this->textBotLang['users']['status']['expired'],
            'on_hold' => $this->textBotLang['users']['status']['on_hold'],
            'Unknown' => $this->textBotLang['users']['status']['unknown']
        ][$userData['status']];
        $remainingVolume = formatBytes($userData['data_limit'] - $userData['used_traffic']);
        if ($result) {
            if (!$this->panelAction($invoice, 'removeTime', fn() => $this->Panel->RemoveUser($invoice['Service_location'], $username),
                ['Status' => 'removeTime'])) return true;
            $message = sprintf($this->textBotLang['users']['notify']['serviceDeleted'], $invoice['username']);
            $reportMessage = sprintf($this->textBotLang['users']['notify']['deleteInfo'], $invoice['username'], $statusText, $daysRemaining, $remainingVolume);
            $this->send_notifactions($invoice, $user, $message, false, $invoice['bottype']);
            $this->sendReportNotification($reportMessage);
            return true;
        }
    }
    private function shouldRemoveServiceـvolume($invoice, $user, $userData, $username, $panel)
    {
        if ($userData['status'] !== 'limited' || !in_array($panel['type'], ['marzban', 'x-ui_single'], true)
            || ($userData['data_limit_reset'] ?? null) !== 'no_reset'
            || empty($userData['data_limit']) || $userData['used_traffic'] < $userData['data_limit']
            || !ctype_digit((string) ($this->setting['cronvolumere'] ?? ''))) return false;
        if (empty($userData['online_at']) or $userData['online_at'] == null) {
            $timelastconect = 0;
        } else {
            $time = strtotime($userData['online_at']);
            if ($time === false)
                return;
            $timelastconect = (time() - $time) / 86400;
        }
        if ($timelastconect <= 0)
            return;
        $timeService = $userData['expire'] - time();
        $daysRemaining = intval($timeService / 86400);
        $removalThreshold = intval($this->setting['cronvolumere']);
        $result = $timelastconect >= $removalThreshold;
        $statusText = [
            'active' => $this->textBotLang['users']['status']['active'],
            'limited' => $this->textBotLang['users']['status']['limited'],
            'disabled' => $this->textBotLang['users']['status']['disabled'],
            'expired' => $this->textBotLang['users']['status']['expired'],
            'on_hold' => $this->textBotLang['users']['status']['on_hold'],
            'Unknown' => $this->textBotLang['users']['status']['unknown']
        ][$userData['status']];
        $remainingVolume = formatBytes($userData['data_limit'] - $userData['used_traffic']);
        if ($result) {
            if (!$this->panelAction($invoice, 'removevolume', fn() => $this->Panel->RemoveUser($invoice['Service_location'], $username),
                ['Status' => 'removevolume'])) return true;
            $message = sprintf($this->textBotLang['users']['notify']['serviceDeleted2'], $username);
            $reportMessage = sprintf($this->textBotLang['users']['notify']['volumeDeleteInfo'], $username, $statusText, $daysRemaining, $remainingVolume, $userData['online_at']);
            $this->send_notifactions($invoice, $user, $message, false, $invoice['bottype']);
            $this->sendReportNotification($reportMessage);
            return true;
        }
    }
    private function active_inbound_expire($invoice, $userData, $panel_info)
    {
        if ($invoice['uuid'] != null || ($userData['data_limit_reset'] ?? '') !== 'no_reset'
            || empty($userData['uuid']) || !is_array($userData['uuid'])
            || !in_array($userData['status'], ['expired', 'limited'], true)) return;
        $inbound = explode('*', $panel_info['inbound_deactive'] ?? '', 2);
        if (empty($inbound[0]) || empty($inbound[1])) return;
        $configs = ['proxies' => [$inbound[0] => new stdClass()], 'inbounds' => [$inbound[0] => [$inbound[1]]]];
        $this->panelAction($invoice, 'inbound',
            fn() => $this->Panel->Modifyuser($invoice['username'], $panel_info['name_panel'], $configs),
            ['uuid' => json_encode($userData['uuid'], JSON_THROW_ON_ERROR)]);
    }
    private function checkTimeExpiration(&$invoice, $user, $userData, $username)
    {
        $validStatuses = ['expired', 'on_hold', 'limited'];
        if (in_array($userData['status'], $validStatuses))
            return;
        $timeRemaining = $userData['expire'] - time();
        $daysRemaining = intval($timeRemaining / self::SECONDS_PER_DAY);
        $warningThreshold = intval($this->setting['daywarn']) * self::SECONDS_PER_DAY;

        $isTimeWarning = $timeRemaining <= $warningThreshold && $timeRemaining > 0;

        if ($isTimeWarning) {
            $message = $this->textBotLang['users']['notify']['greeting2'] .
                sprintf($this->textBotLang['users']['notify']['timeRemaining'], $username, $daysRemaining) .
                sprintf($this->textBotLang['users']['notify']['timeActionHint'], $this->text_Purchased_services) .
                $this->textBotLang['users']['notify']['thanks'];
            $reportMessage = $this->textBotLang['users']['notify']['timeTitle'] .
                sprintf($this->textBotLang['users']['notify']['serviceUsername2'], $invoice['username']) .
                sprintf($this->textBotLang['users']['notify']['serviceStatus2'], $userData['status']) .
                sprintf($this->textBotLang['users']['notify']['remainingDays'], $daysRemaining);
            $state = $this->delivery->deliver('time', $invoice, $user, $message,
                $this->createExtendServiceKeyboard($invoice['id_invoice']));
            if ($state !== 'sent') return false;
            $this->sendReportNotification($reportMessage);
            return true;
        }
    }

    private function send_notifactions($invoice, $status_cron_user, $message, $keyboard_active, $bot_token)
    {
        if (is_array($status_cron_user)) {
            $status_cron_user = $status_cron_user['status_cron'] ?? 1;
        }
        if (intval($status_cron_user) == 0)
            return;
        $keyboard = $this->createExtendServiceKeyboard($invoice['id_invoice']);
        $keyboard = $keyboard_active ? $keyboard : null;
        sendmessage($invoice['id_user'], $message, $keyboard, 'HTML', $bot_token);
    }

    public function createExtendServiceKeyboard($invoiceId)
    {
        return json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $this->textBotLang['keyboard']['renewService'], 'callback_data' => 'extend_' . $invoiceId],
                ],
            ]
        ]);
    }

    private function sendReportNotification($reportMessage)
    {
        if (empty($this->setting['Channel_Report']))
            return;


        telegram('sendmessage', [
            'chat_id' => $this->setting['Channel_Report'],
            'message_thread_id' => $this->reportCron,
            'text' => $reportMessage,
            'parse_mode' => "HTML"
        ]);
    }


}

// Execute the volume monitoring
$volumeMonitor = new ServiceMonitor();
$volumeMonitor->RunNotifactions();
