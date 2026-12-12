<?php
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
require __DIR__ . '/../vendor/autoload.php';
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
$paymentreports = config_get('topic', "paymentreport");
$textbotlang = languagechange();
$data = json_decode(file_get_contents("php://input"), true);
if (($data['payment_status'] ?? null) === 'finished' && is_scalar($data['payment_id'] ?? null)
    && ctype_digit((string) $data['payment_id'])) {
    $pay = StatusPayment($data['payment_id']);
    if (($pay['payment_status'] ?? null) !== 'finished'
        || !is_scalar($pay['payment_id'] ?? null) || (string) $pay['payment_id'] !== (string) $data['payment_id']
        || !is_string($pay['order_id'] ?? null)) {
        return;
    }
    $Payment_report = mirzaGatewayOrder('nowpayment', $pay['invoice_id'] ?? null, true);
    if ($Payment_report && $Payment_report['id_order'] === $pay['order_id']) {
        try {
            if (!claimPaymentPaid($pay['order_id'], 'nowpayment', $Payment_report['id_user'], verified: $Payment_report)
                || !DirectPayment($pay['order_id'], __DIR__ . '/../images.jpg')) {
                return;
            }
        } catch (Throwable $error) {
            error_log('[payment] Delivery exception for payment_report row ' . (int) $Payment_report['id']);
            return;
        }
        $pricecashback = config_get('pay', "cashbacknowpayment");
        $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
        if ($pricecashback != "0") {
            $result = ($Payment_report['price'] * $pricecashback) / 100;
            addBalance($Balance_id['id'], $result);
            $pricecashback = number_format($pricecashback);
            $text_report = sprintf($textbotlang['paymentGateway']['giftReport'], $result);
            sendmessage($Balance_id['id'], $text_report, null, 'HTML');
        }
        $text_reportpayment = sprintf($textbotlang['paymentGateway']['reportNowpayment'], $Balance_id['username'], $Balance_id['id'], $Payment_report['price'], $pay['actually_paid'] ?? '');
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $paymentreports,
                'text' => $text_reportpayment,
                'parse_mode' => "HTML"
            ]);
        }
    }
}