<?php

/** A read-only Telegram check. Only counters and booleans leave this helper. */
final class WebhookHealth
{
    private const PATH = __DIR__ . '/../storage/webhook_health.json';
    private const INTERVAL = 900;

    public static function refresh(string $domain, string $path = self::PATH, ?int $now = null): void
    {
        $now ??= time();
        $lock = $tmp = null;
        try {
            $directory = dirname($path);
            if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) return;
            if (is_link($path) || is_link($path . '.lock')) return;
            $lock = @fopen($path . '.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
            clearstatcache(true, $path);
            if (is_file($path) && filesize($path) <= 1024) {
                $cached = json_decode((string) @file_get_contents($path), true);
                $last = $cached['updated_at'] ?? null;
                if (is_int($last) && $last <= $now && $last > $now - self::INTERVAL) return;
            }

            $tmp = tempnam($directory, 'webhook-');
            if (!$tmp) return;
            $snapshot = ['updated_at'=>$now, 'ok'=>false, 'matches'=>false, 'pending'=>0, 'last_error'=>0];
            try {
                $response = telegram('getWebhookInfo', [], null, false);
                $info = $response['result'] ?? null;
                if (($response['ok'] ?? null) === true && is_array($info) && is_string($info['url'] ?? null)
                    && is_int($info['pending_update_count'] ?? null) && $info['pending_update_count'] >= 0
                    && is_int($info['last_error_date'] ?? 0) && ($info['last_error_date'] ?? 0) >= 0) {
                    $snapshot['ok'] = true;
                    $snapshot['matches'] = $domain !== '' && $info['url'] === 'https://' . rtrim($domain, '/') . '/index.php';
                    $snapshot['pending'] = $info['pending_update_count'];
                    $snapshot['last_error'] = $info['last_error_date'] ?? 0;
                }
            } catch (Throwable $e) {
                // A failed check also consumes this interval. Never cache or log the response.
            }
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
            if (@file_put_contents($tmp, $json) === strlen($json)) @rename($tmp, $path);
        } catch (Throwable $e) {
            // Diagnostics must not interrupt reminders or affect dispatcher completion.
        } finally {
            if ($tmp && is_file($tmp)) @unlink($tmp);
            if (is_resource($lock)) fclose($lock);
        }
    }
}
