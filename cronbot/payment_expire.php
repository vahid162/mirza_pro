<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require __DIR__ . '/../vendor/autoload.php';
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
$textbotlang = languagechange();
$cutoff = time() - 86400;
$stmt = $pdo->prepare("SELECT id_order, id_user, Payment_Method, message_id FROM payment_report WHERE time < ? AND payment_Status = 'Unpaid' AND COALESCE(bottype, '') = ''");
$stmt->execute([date('Y/m/d H:i:s', $cutoff)]);
while ($result = $stmt->fetch(PDO::FETCH_ASSOC)) {
    if (!expirePendingPayment($result['id_order'], $result['id_user'], $result['Payment_Method'], 'Unpaid', 'expire', $cutoff)) {
        continue;
    }
    if (!empty($result['message_id'])) {
        deletemessage($result['id_user'], $result['message_id']);
    }
}
expireAbandonedDiscountOrders($cutoff);

require_once __DIR__ . '/../db/recovery.php';
mirzaReviewStalledDeliveries();
