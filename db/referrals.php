<?php

require_once __DIR__ . '/settlement.php';

// A prior membership report survives administrative resets. It may already
// carry a paid gift, so never reassign or recreate that buyer's membership.
function mirzaRegisterReferral(string $buyer, string $referrer, array $settings, string $testName): ?array
{
    global $pdo;
    if ($buyer === $referrer || !preg_match('/^[1-9][0-9]*$/D', $buyer)
        || !preg_match('/^[1-9][0-9]*$/D', $referrer)) {
        return null;
    }
    if ($pdo->inTransaction()) {
        throw new LogicException('Referral registration must commit before notifications');
    }
    return mirzaSettlementTransaction(static function () use ($pdo, $buyer, $referrer, $settings, $testName) {
        // Use the same user lock order as purchase commissions. The first
        // consistent history read must happen after acquiring both locks.
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $q = $pdo->prepare("SELECT id, username, affiliates, verify, bottype FROM user WHERE id IN (?, ?) ORDER BY id" . $lock);
        $q->execute([$buyer, $referrer]);
        $users = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (in_array((string) $row['bottype'], ['', '0'], true)) $users[$row['id']] = $row;
        }
        if (!isset($users[$buyer], $users[$referrer]) || !in_array((string) $users[$buyer]['affiliates'], ['', '0'], true)) {
            return null;
        }
        $q = $pdo->prepare("SELECT EXISTS(SELECT 1 FROM reagent_report WHERE user_id = ?)
            OR EXISTS(SELECT 1 FROM invoice WHERE id_user = ? AND name_product != ? AND Status NOT IN ('unpaid', 'Unsuccessful'))
            OR EXISTS(SELECT 1 FROM payment_report WHERE id_user = ? AND payment_Status = 'paid')");
        $q->execute([$buyer, $buyer, $testName, $buyer]);
        if (!in_array($q->fetchColumn(), [0, '0'], true)) return null;

        $verified = ($settings['verifybucodeuser'] ?? null) === 'onverify' && (int) $users[$buyer]['verify'] !== 1;
        $verification = $verified ? ", verify = '1', cardpayment = '1'" : '';
        $q = $pdo->prepare("UPDATE user SET affiliates = ?$verification WHERE id = ? AND affiliates = ?");
        $q->execute([$referrer, $buyer, $users[$buyer]['affiliates']]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Referral assignment failed');

        $q = $pdo->prepare("UPDATE user SET affiliatescount = affiliatescount + 1 WHERE id = ?");
        $q->execute([$referrer]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Referral counter failed');

        $q = $pdo->prepare("INSERT INTO reagent_report (user_id, get_gift, time, reagent) VALUES (?, 0, ?, ?)");
        $q->execute([$buyer, date('Y/m/d H:i:s'), $referrer]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Referral report failed');

        return ['verified' => $verified, 'username' => $users[$referrer]['username']];
    });
}
