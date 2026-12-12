<?php

// Called by the CLI dispatcher while its instance lock is held.
function mirzaRotateLogs(string $root, int $threshold = 5242880): void
{
    $storage = $root . '/storage';
    if (!is_dir($storage) || is_link($storage)) {
        return;
    }
    foreach (['error_log' => 'web', 'cronbot/error_log' => 'cron', 'storage/log.txt' => 'changes'] as $name => $label) {
        $path = $root . '/' . $name;
        if (!is_file($path) || is_link($path) || @filesize($path) < $threshold) {
            continue;
        }
        // Keep four previous segments under the web-denied storage directory.
        $prefix = $storage . '/archive-' . $label . '-';
        for ($i = 3; $i > 0; --$i) {
            $from = $prefix . $i . '.log';
            if (is_file($from) && !is_link($from) && !@rename($from, $prefix . ($i + 1) . '.log')) {
                continue 2;
            }
        }
        if (@rename($path, $prefix . '1.log')) {
            @chmod($prefix . '1.log', 0600);
        }
    }
}
