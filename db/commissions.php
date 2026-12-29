<?php

// Called only by the transaction which just won a guarded invoice activation.
// Use the referral captured in the reservation and the full discounted order
// price, including the wallet-paid share. No network calls or schema changes.
function mirzaSettleReferral(array $invoice, string $source): ?array
{
    global $pdo, $textbotlang;
    if (!$pdo->inTransaction()) {
        throw new LogicException('Referral requires the activation transaction');
    }
    $buyer = (string) $invoice['id_user'];
    $referrer = (string) ($invoice['refral'] ?? '');
    $id = (string) $invoice['id_invoice'];
    $test = $textbotlang['common']['labels']['testServiceName'] ?? 'سرویس تست';
    if (!preg_match('/^[1-9][0-9]*$/D', $referrer) || $referrer === $buyer
        || ($invoice['bottype'] ?? '') !== '' || ($invoice['name_product'] ?? '') === $test) {
        return null;
    }
    $price = (string) $invoice['price_product'];
    if (!is_numeric($price) || checkoutAmount($price) === null) {
        throw new RuntimeException('Invalid referral price');
    }
    if ((float) $price <= 0) return null;

    // Serialize a buyer's first-purchase decision before taking a consistent
    // history snapshot. Activation transactions use locking reads up to here.
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $q = $pdo->prepare("SELECT id, affiliates, bottype FROM user WHERE id IN (?, ?) ORDER BY id" . $lock);
    $q->execute([$buyer, $referrer]);
    $users = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (in_array((string) ($row['bottype'] ?? ''), ['', '0'], true)) $users[$row['id']] = $row;
    }
    $policy = $pdo->query('SELECT status_commission, porsant_one_buy FROM affiliates LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if (($policy['status_commission'] ?? null) !== 'oncommission') return null;
    if (!isset($users[$buyer], $users[$referrer]) || (string) $users[$buyer]['affiliates'] !== $referrer) {
        throw new RuntimeException('Referral relationship needs review');
    }

    $first = $policy['porsant_one_buy'] === 'on_buy_porsant';
    if ($first) {
        // A locking lookup also sees newly committed payouts when invoked
        // inside an existing transaction. Do not infer past payouts or backfill.
        $q = $pdo->prepare('SELECT 1 FROM referral_commissions WHERE buyer_id = ? LIMIT 1' . $lock);
        $q->execute([$buyer]);
        if ($q->fetchColumn()) return null;
        $q = $pdo->prepare("SELECT 1 FROM invoice WHERE id_user = ? AND id_invoice <> ?
            AND name_product <> ? AND Status NOT IN ('unpaid','Unsuccessful','failed','review','processing')
            LIMIT 1");
        $q->execute([$buyer, $id, $test]);
        if ($q->fetchColumn()) return null;
    }

    $settings = $pdo->query("SELECT name, value FROM config WHERE scope='setting'
        AND name IN ('affiliatespercentage','scorestatus')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $rate = (string) ($settings['affiliatespercentage'] ?? '');
    if (!preg_match('/^[0-9]+(?:\.[0-9]{1,6})?$/D', $rate) || (float) $rate > 100) {
        throw new RuntimeException('Invalid referral percentage');
    }
    $amount = checkoutAmount((float) $price * (float) $rate / 100);
    if ($amount === null) throw new RuntimeException('Invalid referral amount');
    $points = (int) ($settings['scorestatus'] ?? 0) === 1 ? 2 : 0;
    if ($points && $source !== 'miniapp') {
        $q = $pdo->prepare('SELECT 1 FROM admin WHERE id_admin = ? LIMIT 1');
        $q->execute([$referrer]);
        if ($q->fetchColumn()) $points = 0;
    }
    $created = time();
    $q = $pdo->prepare("INSERT INTO referral_commissions
        (invoice_id, buyer_id, referrer_id, source, purchase_price, rate_percent,
         commission_amount, points, first_buyer_id, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $q->execute([$id, $buyer, $referrer, $source, $price, $rate, $amount, $points, $first ? $buyer : null, $created]);
    addBalance($referrer, $amount);
    if ($points) {
        $q = $pdo->prepare("UPDATE user SET score = COALESCE(score, 0) + ? WHERE id = ?");
        $q->execute([$points, $referrer]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Referral points not applied');
    }
    return compact('buyer', 'referrer', 'source', 'first', 'amount', 'points', 'created');
}

// Only invoked by the successful activation branch after commit. A failed
// Telegram request cannot authorize another credit or undo the purchase.
function mirzaNotifyReferral(?array $event, array $settings, $thread): void
{
    global $pdo, $textbotlang;
    if (!$event || $pdo->inTransaction()) return;
    $mini = $event['source'] === 'miniapp';
    $suffix = $mini ? 'Miniapp' : ($event['source'] === 'gateway' ? 'Fn' : '');
    $key = 'commissionPaid' . $suffix . ($event['first'] ? '' : '2');
    $recipient = $event['referrer'];
    $value = number_format($event['amount']);
    $labels = $textbotlang['users']['affiliates'];
    if ($event['points']) {
        $pointsKey = $mini ? ($event['first'] ? 'pointsEarned2' : 'pointsEarned2b') : 'pointsEarned2Alt';
        sendmessage($recipient, $labels[$pointsKey], null, 'html');
    }
    if (strlen($settings['Channel_Report'] ?? '') > 0) {
        telegram('sendmessage', [
            'chat_id' => $settings['Channel_Report'],
            'message_thread_id' => $thread,
            'text' => sprintf($textbotlang['Admin']['reportgroup'][$key], $value, $recipient,
                $event['buyer'], date('Y/m/d H:i:s', $event['created'])),
            'parse_mode' => 'HTML',
        ]);
    }
    sendmessage($recipient, sprintf($labels[$key], $value), null, 'HTML');
}
