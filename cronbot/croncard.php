<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../db/receipts.php';
require_once __DIR__ . '/../keyboard.php';
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../jdf.php';
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
if ($setting['Bot_Status'] == "botstatusoff")
    return;
$autoconfirm = config_get('pay', "autoconfirmcart");
if ($autoconfirm != "onauto")
    return;
$paymentreports = config_get('topic', "paymentreport");
$textbotlang = languagechange();
if (!is_numeric($setting['timeauto_not_verify'] ?? null) || $setting['timeauto_not_verify'] < 0) return;
$timecheck = $setting['timeauto_not_verify'] * 60;
$stmt = $pdo->prepare("SELECT * FROM payment_report WHERE payment_Status = 'waiting' AND (Payment_Method = 'cart to cart' OR Payment_Method = 'arze digital offline') AND bottype IS NULL");
$stmt->execute();
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $updated = strtotime((string) $row['at_updated']);
    if (!$updated) continue;
    $since_start = time() - $updated;
    if ($since_start >= $timecheck + 3600 || $since_start <= $timecheck) continue;
    if (!card_autoconfirm_allowed($row['id_user'])) continue;
    $Payment_report = $row;
    if (!ReceiptReview::claim($row, $textbotlang['common']['labels']['autoConfirmedByBot'])) continue;
    if (!DirectPayment($row['id_order'], '../images.jpg')) continue;
    $result = ReceiptReview::cashback($row);
    if ($result > 0) {
        sendmessage($row['id_user'], sprintf($textbotlang['users']['Balance']['giftDeposit'], $result), null, 'HTML');
    }
    $text_reportpayment = sprintf($textbotlang['Admin']['reportgroup']['newPaymentAutoConfirm'], $row['id_user'], $Payment_report['price'], $Payment_report['Payment_Method']);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $paymentreports,
            'text' => $text_reportpayment,
            'parse_mode' => "HTML"
        ]);
    }
}
