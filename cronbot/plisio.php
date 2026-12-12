<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../jdf.php';
require __DIR__ . '/../vendor/autoload.php';
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
$paymentreports = config_get('topic', "paymentreport");

function statusplisio($tx_id)
{
    $api_key = getPaySettingValue('apinowpayment');
    $url = 'https://api.plisio.net/api/v1/operations';
    $url .= '?api_key=' . urlencode($api_key);
    $url .= '&search=' . urlencode($tx_id);
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    $response = curl_exec($ch);
    if ($response === false || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
        return null;
    }
    return json_decode($response, true);
}
$list_service = $pdo->prepare("SELECT * FROM payment_report WHERE payment_Status = 'Unpaid' AND Payment_Method = 'plisio' AND COALESCE(bottype, '') = ''");
$list_service->execute();
$textbotlang = languagechange();
while ($Payment_report = ($list_service)->fetch(PDO::FETCH_ASSOC)) {
    if (empty($Payment_report['dec_not_confirmed'])
        || (mirzaGatewayOrder('plisio', $Payment_report['dec_not_confirmed'], true)['id'] ?? null) !== $Payment_report['id'])
        continue;
    $StatusPayment = statusplisio($Payment_report['id_order']);
    if (!is_array($StatusPayment) || !isset($StatusPayment['data']['operations']) || !is_array($StatusPayment['data']['operations']))
        continue;
    $matches = [];
    foreach ($StatusPayment['data']['operations'] as $op) {
        if (!is_array($op) || ($op['txn_id'] ?? $op['id'] ?? null) !== $Payment_report['dec_not_confirmed']) {
            continue;
        }
        if (($op['params']['order_number'] ?? $Payment_report['id_order']) !== $Payment_report['id_order']
            || ($op['order_number'] ?? $Payment_report['id_order']) !== $Payment_report['id_order']) {
            continue;
        }
        $matches[] = $op;
    }
    if (count($matches) !== 1)
        continue;
    $operation = $matches[0];
    $operationStatus = $operation['status'] ?? null;
    if (in_array($operationStatus, ["cancelled", "expired"], true)) {
        if (!expirePendingPayment($Payment_report['id_order'], $Payment_report['id_user'], 'plisio', verified: $Payment_report))
            continue;
        $textexpire = sprintf($textbotlang['users']['Balance']['plisioExpired'], $Payment_report['id_order'], $Payment_report['price']);
        sendmessage($Payment_report['id_user'], $textexpire, null, 'html');
    }
    if ($operationStatus === "completed") {
        if (!claimPaymentPaid($Payment_report['id_order'], 'plisio', $Payment_report['id_user'], verified: $Payment_report))
            continue;
        if (!DirectPayment($Payment_report['id_order'], "../images.jpg"))
            continue;
        $pricecashback = config_get('pay', "chashbackplisio");
        $__q18 = $pdo->prepare("SELECT * FROM user WHERE id = ? LIMIT 1");
        $__q18->bindValue(1, $Payment_report['id_user'], PDO::PARAM_STR);
        $__q18->execute();
        $Balance_id = $__q18->fetch(PDO::FETCH_ASSOC);
        if (!$Balance_id)
            continue;
        if (is_numeric($pricecashback) && $pricecashback > 0 && $pricecashback <= 100) {
            $result = ($Payment_report['price'] * $pricecashback) / 100;
            addBalance($Balance_id['id'], $result);
            $pricecashback = number_format($pricecashback);
            $text_report = sprintf($textbotlang['users']['Balance']['giftDepositPlisio'], $result);
            sendmessage($Balance_id['id'], $text_report, null, 'HTML');
        }
        $text_reportpayment = sprintf($textbotlang['Admin']['reportgroup']['newPaymentPlisio'], $Balance_id['username'], $Balance_id['id'], $Payment_report['price'], $operation['tx_url'][0] ?? '', $operation['invoice_url'] ?? '', $operation['invoice_total_sum'] ?? '');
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
