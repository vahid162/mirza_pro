<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
$setting = config_all('setting');
$textbotlang = languagechange();

// Keep all financial history. Only unlinked stale drafts can relinquish coupons.
expireAbandonedDiscountOrders(time() - 86400);

$stmt = $pdo->prepare("DELETE FROM logs_api WHERE time < :olderThan");
$stmt->execute([':olderThan' => date('Y/m/d H:i:s', time() - 7 * 86400)]);
$deletedLogs = $stmt->rowCount();

if ($deletedLogs > 0 && !isTelegramChatIdEmpty($setting['Channel_Report'] ?? '')) {
    telegram('sendmessage', [
        'chat_id' => $setting['Channel_Report'],
        'message_thread_id' => config_get('topic', "otherreport"),
        'text' => sprintf($textbotlang['Admin']['report']['autoCleanup'], 0, $deletedLogs),
        'parse_mode' => "HTML",
    ]);
}
