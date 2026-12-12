<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../db/notification_delivery.php';
require_once __DIR__ . '/../db/webhook_health.php';

final class OnHoldMonitor
{
    private NotificationDelivery $delivery;
    private PDOStatement $lookup;

    public function __construct(private PDO $pdo, ?Closure $send = null)
    {
        $this->delivery = new NotificationDelivery(new NotificationScan($pdo), $send);
        $this->lookup = $pdo->prepare("SELECT i.*, u.id AS owner_id, u.status_cron AS owner_notify, u.bottype AS owner_bot,
            EXISTS(SELECT 1 FROM service_other s WHERE s.id_user=i.id_user AND s.username=i.username AND s.type='change_location') AS transferred
            FROM invoice i LEFT JOIN user u ON u.id=i.id_user
            WHERE i.username=? AND i.Service_location=? AND i.Status IN ('active', 'sendedwarn', 'send_on_hold') LIMIT 2");
    }

    private function remind(array $panel, string $username, array $settings, string $template): string
    {
        $this->lookup->execute([$username, $panel['name_panel']]);
        $rows = $this->lookup->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) return 'skip';
        $invoice = $rows[0];
        if ($invoice['username'] !== $username || $invoice['Service_location'] !== $panel['name_panel']
            || !in_array($invoice['Status'], ['active','sendedwarn'], true) || $invoice['transferred']
            || !ctype_digit((string) $invoice['time_sell']) || (int) $invoice['time_sell'] <= 0
            || time() - (int) $invoice['time_sell'] < 86400 * (int) $settings['on_hold_day']) return 'skip';
        $invoice['monitor_panel'] = $panel['id'];
        $owner = ['id'=>$invoice['owner_id'], 'status_cron'=>$invoice['owner_notify'], 'bottype'=>$invoice['owner_bot']];
        $text = sprintf($template, htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $settings['on_hold_day'], $settings['id_support'] ?? '');
        return $this->delivery->deliver('on_hold', $invoice, $owner, $text);
    }

    /** The health file contains only numeric panel IDs, counters and timestamps. */
    public function run(array $settings, string $template, string $healthPath, callable $fetch): int
    {
        $start = hrtime(true);
        $enabled = json_decode($settings['cron_status'] ?? '', true)['on_hold'] ?? false;
        $enabled = in_array($enabled, [true, 1, '1'], true) && ctype_digit((string) ($settings['on_hold_day'] ?? ''));
        $previous = is_file($healthPath) ? json_decode((string) file_get_contents($healthPath), true) : [];
        $cursor = (int) ($previous['cursor'] ?? 0);
        $panels = $this->pdo->prepare("SELECT p.id, p.name_panel FROM marzban_panel p
            WHERE p.type='marzban' AND p.status='active' AND p.name_panel <> ''
            AND NOT EXISTS (SELECT 1 FROM marzban_panel q WHERE q.name_panel=p.name_panel AND q.id<>p.id)
            ORDER BY CASE WHEN p.id > ? THEN 0 ELSE 1 END, p.id LIMIT 25");
        $panels->execute([$cursor]);
        $failedPanels = 0;
        $remaining = 20;
        $stats = [];
        foreach ($panels->fetchAll(PDO::FETCH_ASSOC) as $panel) {
            $panelStart = hrtime(true);
            if ($panelStart - $start >= 25_000_000_000) break;
            $cursor = (int) $panel['id'];
            $row = ['id'=>$cursor, 'ok'=>false, 'scanned'=>0, 'sent'=>0, 'held'=>0, 'retry'=>0, 'failed'=>0,
                'http_status'=>0, 'curl_errno'=>0];
            try {
                $response = $fetch($panel['name_panel'], 'on_hold');
                $error = 'invalid_users_response';
                if (!empty($response['error']) || !is_array($response['users'] ?? null) || !array_is_list($response['users'])) {
                    $row['http_status'] = (int) ($response['http_status'] ?? 0);
                    $row['curl_errno'] = (int) ($response['curl_errno'] ?? 0);
                } else {
                    $row['ok'] = true;
                    foreach ($response['users'] as $user) {
                        ++$row['scanned'];
                        if (!$enabled || $remaining < 1 || ($user['status'] ?? '') !== 'on_hold'
                            || !is_string($user['username'] ?? null) || $user['username'] === '') continue;
                        if (hrtime(true) - $start >= 25_000_000_000) break;
                        $result = $this->remind($panel, $user['username'], $settings, $template);
                        if ($result !== 'skip') {
                            ++$row[$result];
                            --$remaining;
                        }
                    }
                }
            } catch (Throwable $e) {
                $row['ok'] = false;
                $error = 'request_exception';
            }
            if (!$row['ok']) {
                ++$failedPanels;
                error_log(sprintf('on_hold: panel_id=%d error=%s http_status=%d curl_errno=%d',
                    $cursor, $error, $row['http_status'], $row['curl_errno']));
            }
            $row['duration_ms'] = (int) ((hrtime(true) - $panelStart) / 1000000);
            $stats[] = $row;
        }
        $health = ['updated_at'=>time(), 'enabled'=>$enabled, 'cursor'=>$cursor, 'panels'=>$stats];
        $dir = dirname($healthPath);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) return $failedPanels;
        $tmp = tempnam($dir, 'notify-');
        if (!$tmp || file_put_contents($tmp, json_encode($health, JSON_THROW_ON_ERROR)) === false || !rename($tmp, $healthPath)) {
            if ($tmp && is_file($tmp)) unlink($tmp);
            error_log('Unable to write notification health');
        }
        return $failedPanels;
    }
}

$setting = config_all('setting');
$textbotlang = languagechange();
$failedPanels = (new OnHoldMonitor($pdo))->run($setting, $textbotlang['users']['notify']['onHoldReminder'],
    dirname(__DIR__) . '/storage/notification_health.json', 'getusers');
WebhookHealth::refresh((string) ($domainhosts ?? ''));
if ($failedPanels > 0) {
    throw new RuntimeException("on_hold: $failedPanels panel scan(s) failed; see error_log");
}
