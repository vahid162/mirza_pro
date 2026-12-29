<?php

// Count current relationships, including after an administrative unlink.
// The legacy counter can include removed users and is not a payment ledger.
function mirzaReferralCounts(array $ids): array
{
    global $pdo;
    if (!$ids) return [];
    $params = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT affiliates, COUNT(*) FROM user
        WHERE affiliates IN ($params) AND id <> affiliates AND affiliates <> '0' GROUP BY affiliates");
    $stmt->execute(array_values($ids));
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

function mirzaReferralCount(string $referrer): int
{
    return (int)(mirzaReferralCounts([$referrer])[$referrer] ?? 0);
}

function mirzaReferrerPage(int $page): array
{
    global $pdo;
    $page = max(1, $page);
    $stmt = $pdo->prepare("SELECT u.id, u.username FROM user u
        JOIN (SELECT DISTINCT affiliates FROM user WHERE affiliates <> '0' AND affiliates <> id) r
        ON u.id = r.affiliates ORDER BY u.id LIMIT 11 OFFSET ?");
    $stmt->bindValue(1, ($page - 1) * 10, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows && $page > 1) return mirzaReferrerPage(1);
    return [$page, array_slice($rows, 0, 10), count($rows) > 10];
}

// Keep the membership claim and both wallet credits together. No external
// calls while locks are held. Ignore old claim buttons when gifts are off.
function mirzaClaimReferralGift(string $buyer, string $referrer): array
{
    global $pdo;
    return mirzaSettlementTransaction(static function () use ($pdo, $buyer, $referrer) {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $policy = $pdo->query("SELECT Discount, price_Discount FROM affiliates LIMIT 1" . $lock)->fetch(PDO::FETCH_ASSOC);
        $price = checkoutAmount($policy['price_Discount'] ?? null);
        if (($policy['Discount'] ?? '') !== 'onDiscountaffiliates' || !$price) {
            return ['state' => 'disabled'];
        }
        if ($buyer === $referrer || !preg_match('/^[1-9][0-9]*$/D', $referrer)) {
            return ['state' => 'missing'];
        }
        $users = $pdo->prepare("SELECT id, affiliates, Balance FROM user WHERE id IN (?, ?) ORDER BY id" . $lock);
        $users->execute([$buyer, $referrer]);
        $rows = $users->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        if (!isset($rows[$buyer], $rows[$referrer]) || (string)$rows[$buyer]['affiliates'] !== $referrer) {
            return ['state' => 'missing'];
        }
        $query = $pdo->prepare("SELECT reagent, get_gift FROM reagent_report WHERE user_id = ?" . $lock);
        $query->execute([$buyer]);
        $report = $query->fetch(PDO::FETCH_ASSOC);
        if (!$report || (string)$report['reagent'] !== $referrer) {
            return ['state' => 'mismatch'];
        }
        if ((int)$report['get_gift'] === 1) return ['state' => 'claimed'];
        $claim = $pdo->prepare("UPDATE reagent_report SET get_gift = 1 WHERE user_id = ? AND reagent = ? AND get_gift = 0");
        $claim->execute([$buyer, $referrer]);
        if ($claim->rowCount() !== 1) throw new RuntimeException('Membership claim was not recorded');
        // Keep the existing per-wallet rounding rule.
        $amount = checkoutAmount($price / 2);
        addBalance($referrer, $amount);
        addBalance($buyer, $amount);
        return ['state' => 'paid', 'amount' => $amount, 'referrer' => $referrer,
            'beforeBuyer' => (int)$rows[$buyer]['Balance'], 'beforeReferrer' => (int)$rows[$referrer]['Balance']];
    });
}
