<?php
require_once __DIR__ . '/notification_scan.php';

final class NotificationDelivery
{
    private const MAX_ATTEMPTS = 3;
    private array $cooldown = [];

    public function __construct(private NotificationScan $scan, private ?Closure $send = null) {}

    public static function matchesOwner(array $invoice, array $user): bool
    {
        return preg_match('/^[1-9][0-9]*$/D', (string) $invoice['id_user'])
            && (string) $invoice['id_user'] === (string) ($user['id'] ?? '')
            && ($invoice['bottype'] ?: null) === (($user['bottype'] ?? null) ?: null);
    }

    /** Hold the attempt before sending. A crash or uncertain reply cannot trigger a duplicate. */
    public function deliver(string $kind, array &$invoice, array $user, string $text, ?string $keyboard = null): string
    {
        if (!in_array($kind, ['time', 'volume', 'on_hold'], true)
            || !self::matchesOwner($invoice, $user) || (int) ($user['status_cron'] ?? 1) !== 1) return 'skip';
        $flags = NotificationScan::flags($invoice);
        if (!empty($flags[$kind]) || ($kind === 'on_hold' && $invoice['Status'] === 'send_on_hold')) return 'skip';
        $previous = $flags['delivery'][$kind] ?? null;
        if ($previous !== null && ($previous['state'] ?? '') !== 'retry') return 'skip';
        $attempts = max(0, (int) ($previous['attempts'] ?? 0));
        if ($attempts >= self::MAX_ATTEMPTS || (int) ($previous['after'] ?? 0) > time()) return 'skip';

        $token = $invoice['bottype'] ?: null;
        $key = hash('sha256', (string) $token);
        if (($this->cooldown[$key] ?? 0) > time()) {
            return $this->retry($kind, $invoice, $flags, $attempts, $this->cooldown[$key]);
        }
        $flags['delivery'][$kind] = ['state'=>'held', 'attempts'=>++$attempts, 'at'=>time()];
        if (!$this->scan->save($invoice, $flags)) return 'skip';
        try {
            // One transport operation only. No fallback or automatic chunk replays.
            $send = $this->send ?? 'telegram';
            $reply = $send('sendmessage', ['chat_id'=>$invoice['id_user'], 'text'=>$text,
                'reply_markup'=>$keyboard, 'parse_mode'=>'HTML'], $token, false);
        } catch (Throwable $e) {
            return 'held';
        }
        if (($reply['ok'] ?? null) === true && is_int($reply['result']['message_id'] ?? null)
            && $reply['result']['message_id'] > 0) {
            unset($flags['delivery'][$kind]);
            if (empty($flags['delivery'])) unset($flags['delivery']);
            $changes = [];
            if ($kind === 'on_hold') $changes['Status'] = 'send_on_hold';
            else $flags[$kind] = true;
            return $this->scan->save($invoice, $flags, $changes) ? 'sent' : 'held';
        }
        $code = $reply['error_code'] ?? null;
        if (($reply['ok'] ?? null) !== false || !in_array($code, [400, 403, 429], true)) return 'held';
        if ($code === 429) {
            // A dispatcher-wide cooldown can defer this call before transport.
            if (($reply['deferred'] ?? false) === true) --$attempts;
            $delay = $reply['parameters']['retry_after'] ?? 60;
            if (!is_int($delay) || $delay < 1) $delay = 60;
            $this->cooldown[$key] = time() + min(86400, $delay);
            if ($delay <= 86400 && $attempts < self::MAX_ATTEMPTS) {
                return $this->retry($kind, $invoice, $flags, $attempts, $this->cooldown[$key]);
            }
        }
        $flags['delivery'][$kind] = ['state'=>'failed', 'attempts'=>$attempts, 'at'=>time(), 'code'=>$code];
        return $this->scan->save($invoice, $flags) ? 'failed' : 'held';
    }

    private function retry(string $kind, array &$invoice, array $flags, int $attempts, int $after): string
    {
        $flags['delivery'][$kind] = ['state'=>'retry', 'attempts'=>$attempts, 'after'=>$after];
        if ($kind !== 'on_hold') {
            // Earlier reminders can be retried before the hourly service poll.
            $flags['monitor'] = ['attempt'=>time(), 'retry_after'=>min($after, time()+3600, $flags['monitor']['retry_after'] ?? PHP_INT_MAX)];
        }
        return $this->scan->save($invoice, $flags) ? 'retry' : 'held';
    }
}
