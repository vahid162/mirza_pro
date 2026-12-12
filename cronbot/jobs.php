<?php

function mirza_cron_jobs(): array
{
    return [
        ['job' => 'croncard', 'schedule' => '*/1 * * * *', 'title' => 'تأیید خودکار رسید کارت به کارت'],
        ['job' => 'NoticationsService', 'schedule' => '*/1 * * * *', 'title' => 'ارسال اعلان‌های ربات'],
        ['job' => 'sendmessage', 'schedule' => '*/1 * * * *', 'title' => 'صف ارسال پیام همگانی'],
        ['job' => 'activeconfig', 'schedule' => '*/1 * * * *', 'title' => 'فعال‌سازی سرویس‌های خریداری‌شده'],
        ['job' => 'disableconfig', 'schedule' => '*/1 * * * *', 'title' => 'غیرفعال‌سازی سرویس‌های منقضی'],
        ['job' => 'iranpay1', 'schedule' => '*/1 * * * *', 'title' => 'پیگیری پرداخت‌های ایران‌پی'],
        ['job' => 'gift', 'schedule' => '*/2 * * * *', 'title' => 'پردازش کدهای هدیه'],
        ['job' => 'configtest', 'schedule' => '*/2 * * * *', 'title' => 'مدیریت سرویس‌های تست'],
        ['job' => 'plisio', 'schedule' => '*/3 * * * *', 'title' => 'پیگیری پرداخت‌های ارز دیجیتال'],
        ['job' => 'payment_expire', 'schedule' => '*/5 * * * *', 'title' => 'انقضای فاکتورهای پرداخت‌نشده'],
        ['job' => 'alert_balance', 'schedule' => '*/2 * * * *', 'title' => 'هشدار کمبود موجودی کیف پول'],
        // Keep invoice history until the operator explicitly chooses a retention policy.
        ['job' => 'statusday', 'schedule' => '*/15 * * * *', 'title' => 'گزارش وضعیت روزانه'],
        ['job' => 'on_hold', 'schedule' => '*/15 * * * *', 'title' => 'سرویس‌های در حالت انتظار'],
        ['job' => 'uptime_node', 'schedule' => '*/15 * * * *', 'title' => 'پایش وضعیت نودها'],
        ['job' => 'uptime_panel', 'schedule' => '*/15 * * * *', 'title' => 'پایش وضعیت پنل‌ها'],
        ['job' => 'expireagent', 'schedule' => '*/30 * * * *', 'title' => 'انقضای اشتراک نمایندگان'],
        ['job' => 'backupbot', 'schedule' => '0 */5 * * *', 'title' => 'پشتیبان‌گیری ربات‌ساز'],
        ['job' => 'lottery', 'schedule' => '*/1 * * * *', 'title' => 'قرعه‌کشی و امتیازات'],
    ];
}

function mirza_cron_dispatcher_path(): string
{
    return __DIR__ . '/run.php';
}

function mirza_cron_stagger_seconds(string $seed = ''): int
{
    if ($seed === '') {
        $seed = dirname(__DIR__);
    }

    return (int) (sprintf('%u', crc32($seed)) % 20);
}

function mirza_cron_php_binary(): string
{
    $php = PHP_BINDIR . '/php';
    // Executable discovery is optional when open_basedir excludes system paths.
    if (@is_executable($php)) {
        return $php;
    }
    if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && PHP_BINARY !== '' && @is_executable(PHP_BINARY)) {
        return PHP_BINARY;
    }
    if (@is_executable('/usr/bin/php')) {
        return '/usr/bin/php';
    }

    return 'php';
}

function mirza_cron_dispatcher_command(string $seed = ''): string
{
    $sleep = mirza_cron_stagger_seconds($seed);
    $php = mirza_cron_php_binary();
    $path = mirza_cron_dispatcher_path();

    return '* * * * * sleep ' . $sleep . '; ' . $php . ' ' . $path . ' >/dev/null 2>&1';
}

function mirza_cron_dispatcher_curl_command(string $baseUrl): string
{
    return '* * * * * curl -s ' . rtrim($baseUrl, '/') . '/cronbot/run.php > /dev/null 2>&1';
}

function mirza_cron_error(Throwable $error): string
{
    $text = $error->getMessage();
    if (preg_match('/^(?:on_hold: [0-9]+ panel scan\(s\) failed; see error_log|panel sync: [0-9]+ unconfirmed)$/D', $text)) {
        return $text;
    }
    return get_debug_type($error) . ' code=' . (int) $error->getCode();
}

// Keep the menu's time/error fields and fourteen calendar days in the scheduler timezone.
function mirza_cron_result(array $previous, int $started, int $finished, int $elapsedNs, ?string $error): array
{
    $today = (new DateTimeImmutable('@' . $started))->setTimezone(new DateTimeZone('Asia/Tehran'));
    $daily = [];
    for ($i = 13; $i >= 0; --$i) {
        $day = $today->modify("-$i days")->format('Y-m-d');
        $counts = $previous['daily'][$day] ?? null;
        if (is_array($counts) || $i === 0) {
            $daily[$day] = [
                'success' => max(0, (int) ($counts['success'] ?? 0)),
                'failure' => max(0, (int) ($counts['failure'] ?? 0)),
            ];
        }
    }
    ++$daily[$day][$error === null ? 'success' : 'failure'];
    $priorSuccess = $previous['last_success_at'] ?? (empty($previous['error']) ? ($previous['time'] ?? null) : null);
    $priorFailure = $previous['last_failure_at'] ?? (!empty($previous['error']) ? ($previous['time'] ?? null) : null);
    return [
        'time' => $started,
        'error' => $error,
        'duration_ms' => round(max(0, $elapsedNs) / 1000000, 3),
        'last_success_at' => $error === null ? $finished : $priorSuccess,
        'last_failure_at' => $error !== null ? $finished : $priorFailure,
        'daily' => $daily,
    ];
}

function mirza_cron_store_status(string $file, array $status): bool
{
    $dir = dirname($file);
    if (is_link($dir) || is_link($file) || (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))) {
        return false;
    }
    // The dispatcher lock is held. Atomic replacement keeps readers off partial JSON.
    $tmp = $file . '.tmp';
    if (is_link($tmp) || (file_exists($tmp) && !@unlink($tmp))) {
        return false;
    }
    $json = json_encode($status, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || !($stream = @fopen($tmp, 'xb'))) {
        return false;
    }
    $ok = @fwrite($stream, $json) === strlen($json) && @fflush($stream);
    fclose($stream);
    if ($ok && @rename($tmp, $file)) {
        return true;
    }
    @unlink($tmp);
    return false;
}
