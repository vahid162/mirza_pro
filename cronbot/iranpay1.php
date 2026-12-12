<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../function.php';
require __DIR__ . '/../vendor/autoload.php';
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
$paymentreports = config_get('topic', "paymentreport");
$textbotlang = languagechange();
$list_service = $pdo->prepare("SELECT * FROM payment_report WHERE payment_Status = 'Unpaid' AND Payment_Method = 'Currency Rial 3'
    AND (bottype IS NULL OR bottype = '') AND dec_not_confirmed IS NOT NULL AND dec_not_confirmed <> ''
    ORDER BY RAND() LIMIT 10");
$list_service->execute();
while ($Payment_report = ($list_service)->fetch(PDO::FETCH_ASSOC)) {
    $verified = mirzaGatewayOrder('Currency Rial 3', $Payment_report['dec_not_confirmed'], true);
    if (!$verified || $verified['id'] !== $Payment_report['id']) {
        continue;
    }
    $raw = verifpay($Payment_report['dec_not_confirmed']);
    $status = is_string($raw) ? json_decode($raw, true) : null;
    if (!in_array($status['success'] ?? null, [true, 1, '1'], true)
        || ($status['data']['status'] ?? null) !== 'approved'
        || (isset($status['data']['id']) && (string) $status['data']['id'] !== (string) $Payment_report['dec_not_confirmed'])) {
        continue;
    }
    try {
        if (!claimPaymentPaid($Payment_report['id_order'], 'Currency Rial 3', $Payment_report['id_user'], verified: $Payment_report)
            || !DirectPayment($Payment_report['id_order'], __DIR__ . '/../images.jpg')) {
            continue;
        }
    } catch (Throwable $error) {
        error_log('[payment] Delivery exception for payment_report row ' . (int) $Payment_report['id']);
        continue;
    }
    $pricecashback = config_get('pay', "chashbackiranpay1");
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
    if ($pricecashback != "0") {
        $result = ($Payment_report['price'] * $pricecashback) / 100;
        addBalance($Balance_id['id'], $result);
        $text_report = sprintf($textbotlang['users']['Balance']['giftDepositIranpay'], $result);
        sendmessage($Balance_id['id'], $text_report, null, 'HTML');
    }
    $text_reportpayment = sprintf($textbotlang['Admin']['reportgroup']['newPaymentIranpay'], $Balance_id['username'], $Balance_id['id'], $Payment_report['price']);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $paymentreports,
            'text' => $text_reportpayment,
            'parse_mode' => "HTML"
        ]);
    }
    mirzaRecordGatewayResult($Payment_report, $status);
}