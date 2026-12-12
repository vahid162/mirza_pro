<?php

// After updating existing vpnbot instances from vpnbot/update (preserve their
// config.php, data and product files), re-register their clean webhook URLs.
// CLI only, does not migrate tables or change the main bot registration.
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--register-agent-webhooks') {
    chdir(__DIR__);
    require_once __DIR__ . '/function.php';
    require_once __DIR__ . '/botapi.php';
    $agents = $pdo->query("SELECT id, id_user, username, bot_token, webhook_secret FROM botsaz");
    $failed = 0;
    foreach ($agents as $agent) {
        if (!registerExistingAgentWebhook($agent)) {
            $failed++;
        }
    }
    if ($failed) {
        fwrite(STDERR, "Webhook registration failed for $failed agent(s).\n");
        exit(1);
    }
    exit(0);
}

require_once __DIR__ . '/db/bootstrap.php';

foreach (['Marzban.php', 'marzneshin.php', 'hiddify.php', 'ibsng.php', 'mikrotik.php', 'mirza_agent.php', 'nexora.php', 'Rebecca.php', 'WGDashboard.php', 'wg_mate.php', 'x-ui_single.php', 'alireza_single.php', 's_ui.php'] as $oldPanelFile) {
    if (is_file(__DIR__ . '/' . $oldPanelFile)) {
        @unlink(__DIR__ . '/' . $oldPanelFile);
    }
}

$setting = config_all('setting');
if (intval($setting['Channel_Report'] ?? 0) != 0) {
    syncReportTopics($setting['Channel_Report'], languagechange());
}

if (!registerMainWebhook()) {
    error_log('Telegram webhook registration failed');
    http_response_code(502);
    exit(1);
}
