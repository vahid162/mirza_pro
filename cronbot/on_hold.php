<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
$textbotlang = languagechange();
$ManagePanel = new ManagePanel();

$setting = config_all('setting');
// A panel username alone is not proof of settlement. A reserved or disputed
// purchase must never turn into a usable subscription via a reminder.
$lookupHold = $pdo->prepare("SELECT id_invoice, id_user, username, Service_location, Status, time_sell, bottype
    FROM invoice WHERE username = ? AND Service_location = ? LIMIT 2");
$claimHold = $pdo->prepare("UPDATE invoice SET Status = 'send_on_hold'
    WHERE id_invoice = ? AND id_user = ? AND username = ? AND Service_location = ?
      AND Status = ? AND COALESCE(bottype, '') = ''
      AND NOT EXISTS (SELECT 1 FROM service_other WHERE username = ? AND type = 'change_location')");
$stmt = $pdo->prepare("SELECT * FROM marzban_panel WHERE type = 'marzban'  ORDER BY RAND() LIMIT 25");
$stmt->execute();
$failedPanels = 0;
while ($panel = $stmt->fetch(PDO::FETCH_ASSOC)) {
    try {
        $response = getusers($panel['name_panel'], "on_hold");
    } catch (Throwable $e) {
        $response = ['error' => 'request_exception'];
    }
    if (!is_array($response) || !is_array($response['users'] ?? null)) {
        $failedPanels++;
        error_log(sprintf('on_hold: panel_id=%d error=%s http_status=%d curl_errno=%d',
            (int) ($panel['id'] ?? 0), $response['error'] ?? 'invalid_users_response',
            (int) ($response['http_status'] ?? 0), (int) ($response['curl_errno'] ?? 0)));
        continue;
    }
    foreach ($response['users'] as $user) {
        if ($user['status'] !== 'on_hold') continue;
        $lookupHold->execute([$user['username'], $panel['name_panel']]);
        $matches = $lookupHold->fetchAll(PDO::FETCH_ASSOC);
        if (count($matches) !== 1) continue;
        $invoice = $matches[0];
        if ($invoice['username'] !== $user['username'] || $invoice['Service_location'] !== $panel['name_panel']
            || ($invoice['bottype'] ?? '') !== ''
            || !in_array($invoice['Status'], ['active', 'sendedwarn', 'end_of_time', 'end_of_volume'], true)
            || !ctype_digit((string) $invoice['time_sell'])
            || (time() - $invoice['time_sell']) / 86400 < $setting['on_hold_day']) {
            continue;
        }
        $line = $invoice['username'];
        $claimHold->execute([$invoice['id_invoice'], $invoice['id_user'], $line,
            $panel['name_panel'], $invoice['Status'], $line]);
        if ($claimHold->rowCount() !== 1) continue;
        clearSelectCache('invoice');
        $text = sprintf($textbotlang['users']['notify']['onHoldReminder'], $line, $setting['on_hold_day'], $setting['id_support']);
        sendmessage($invoice['id_user'], $text, null, 'HTML');
    }
}
if ($failedPanels > 0) {
    throw new RuntimeException("on_hold: $failedPanels panel scan(s) failed; see error_log");
}
