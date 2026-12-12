<?php

// All mutations use the caller's transaction when checkout or settlement is in progress.
function discountAtomic(callable $operation)
{
    global $pdo;
    static $depth = 0;
    $outer = $pdo->inTransaction();
    $savepoint = 'mirza_coupon_' . ++$depth;
    try {
        $outer ? $pdo->exec("SAVEPOINT $savepoint") : $pdo->beginTransaction();
        try {
            $result = $operation();
            $outer ? $pdo->exec("RELEASE SAVEPOINT $savepoint") : $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                if ($outer) {
                    $pdo->exec("ROLLBACK TO SAVEPOINT $savepoint");
                    $pdo->exec("RELEASE SAVEPOINT $savepoint");
                } else {
                    $pdo->rollBack();
                }
            }
            throw $e;
        }
    } finally {
        --$depth;
    }
}

function discountLockedRows(string $sql, array $params): array
{
    global $pdo;
    $stmt = $pdo->prepare($sql . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function discountWrite(string $sql, array $params): void
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Reservation state changed');
    }
}

// Request-local proof for immediate compensation and for attaching a reservation to a new order.
function &discountReceipt($code, $userId)
{
    static $receipts = [];
    return $receipts[(string) $userId][strtolower((string) $code)];
}

function consumeDiscountCode($code, $userId, ?array $expectedCoupon = null, ?string $purpose = null): bool
{
    global $pdo, $textbotlang;
    if (!is_string($code) || $code === '' || (string) $userId === '') {
        return false;
    }
    $receipt = &discountReceipt($code, $userId);
    $receipt = null;
    return discountAtomic(static function () use ($pdo, $code, $userId, $expectedCoupon, $purpose, $textbotlang, &$receipt) {
        $rows = discountLockedRows('SELECT * FROM discountsell WHERE codeDiscount = ? LIMIT 2', [$code]);
        if (count($rows) !== 1) {
            return false;
        }
        $coupon = $rows[0];
        // Prices and eligibility used to quote the order must still be authoritative.
        foreach (['id', 'codeDiscount', 'price', 'agent', 'type', 'code_product', 'code_panel', 'usefirst', 'time'] as $key) {
            if ($expectedCoupon !== null && (string) ($expectedCoupon[$key] ?? '') !== (string) $coupon[$key]) {
                return false;
            }
        }
        foreach (['usedDiscount', 'limitDiscount', 'useuser', 'time', 'price'] as $key) {
            if (!ctype_digit((string) $coupon[$key])) {
                return false;
            }
        }
        $used = (int) $coupon['usedDiscount'];
        $expires = (int) $coupon['time'];
        if (($expires && time() >= $expires) || $used >= (int) $coupon['limitDiscount']
            || (int) $coupon['price'] < 1 || (int) $coupon['price'] > 100
            || ($purpose !== null && !in_array($coupon['type'], [$purpose, 'all'], true))) {
            return false;
        }
        $uses = discountLockedRows('SELECT id FROM giftcodeconsumed WHERE id_user = ? AND code = ?', [$userId, $code]);
        if (count($uses) >= (int) $coupon['useuser']) {
            return false;
        }
        if (($purpose ?? $coupon['type']) === 'buy' && $coupon['usefirst'] == '1'
            && discountLockedRows("SELECT id_invoice FROM invoice WHERE id_user = ? AND name_product != ?
                AND Status NOT IN ('unpaid','Unsuccessful','failed') LIMIT 1", [$userId, $textbotlang['common']['labels']['testServiceName'] ?? ''])) {
            return false;
        }
        discountWrite('UPDATE discountsell SET usedDiscount = ? WHERE id = ? AND usedDiscount = ?', [$used + 1, $coupon['id'], $coupon['usedDiscount']]);
        discountWrite('INSERT INTO giftcodeconsumed (id_user, code) VALUES (?, ?)', [$userId, $code]);
        $receipt = ['discount_id' => (int) $coupon['id'], 'discount_use_id' => (int) $pdo->lastInsertId()];
        clearSelectCache('discountsell');
        clearSelectCache('giftcodeconsumed');
        return true;
    });
}

function discountOrderFields(string $table): array
{
    return match ($table) {
        'invoice' => ['id_invoice', 'Status', 'notifctions', 'Unsuccessful'],
        'service_other' => ['id', 'status', 'value', 'failed'],
    };
}

function discountOrderCode(string $table, array $row): string
{
    $code = $table === 'invoice' ? ($row['discount_code'] ?? '') : (json_decode((string) ($row['value'] ?? ''), true)['discount_code'] ?? '');
    return is_string($code) ? $code : '';
}

function discountSaveMetadata(string $table, $id, array $metadata, bool $released = false): void
{
    [$pk, , $field] = discountOrderFields($table);
    $data = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (($table === 'service_other' && mb_strlen($data, 'UTF-8') > 1000) || strlen($data) > 65535) {
        throw new LengthException('Order metadata exceeds column size');
    }
    $clear = $released && $table === 'invoice' ? ', discount_code = NULL' : '';
    discountWrite("UPDATE $table SET $field = ?$clear WHERE $pk = ?", [$data, $id]);
    clearSelectCache($table);
}

function bindOrderDiscount(string $table, $id, $userId, string $code): bool
{
    return discountAtomic(static function () use ($table, $id, $userId, $code) {
        [$pk, $status, $field] = discountOrderFields($table);
        $receipt = &discountReceipt($code, $userId);
        $row = discountLockedRows("SELECT * FROM $table WHERE $pk = ? AND id_user = ?", [$id, $userId])[0] ?? null;
        $metadata = json_decode((string) ($row[$field] ?? ''), true);
        if (!$receipt || !$row || !is_array($metadata) || !in_array($row[$status], ['unpaid', 'processing'], true)
            || discountOrderCode($table, $row) !== $code || isset($metadata['discount_use_id'])) {
            throw new RuntimeException('Cannot bind coupon to checkout');
        }
        discountSaveMetadata($table, $id, $receipt + $metadata);
        $receipt = null;
        return true;
    });
}

// Never infer which use to undo from a user/code pair when several histories fit.
function discountRestoreUse(string $code, $userId, array $receipt): bool
{
    $coupons = discountLockedRows('SELECT id, usedDiscount FROM discountsell WHERE codeDiscount = ? LIMIT 2', [$code]);
    $coupon = $coupons[0] ?? null;
    if (count($coupons) !== 1 || !ctype_digit((string) $coupon['usedDiscount']) || (int) $coupon['usedDiscount'] < 1) {
        return false;
    }
    if (isset($receipt['discount_use_id']) || isset($receipt['discount_id'])) {
        if ((int) ($receipt['discount_id'] ?? 0) !== (int) $coupon['id'] || empty($receipt['discount_use_id'])) {
            return false;
        }
        $uses = discountLockedRows('SELECT id FROM giftcodeconsumed WHERE id = ? AND id_user = ? AND code = ?', [$receipt['discount_use_id'], $userId, $code]);
    } else {
        // Legacy orders lack a receipt. A wallet gift with the same code or another
        // order for this user would make even a single consumption ambiguous.
        if (discountLockedRows('SELECT id FROM discount WHERE code = ? LIMIT 1', [$code])) {
            return false;
        }
        $others = count(discountLockedRows('SELECT id_invoice FROM invoice WHERE id_user = ? AND discount_code = ? LIMIT 2', [$userId, $code]));
        foreach (discountLockedRows("SELECT value FROM service_other WHERE id_user = ? AND value LIKE '%discount_code%'", [$userId]) as $other) {
            $others += (int) (strcasecmp(discountOrderCode('service_other', $other), $code) === 0);
        }
        if ($others !== 1) {
            return false;
        }
        $uses = discountLockedRows('SELECT id FROM giftcodeconsumed WHERE id_user = ? AND code = ? LIMIT 2', [$userId, $code]);
    }
    if (count($uses) !== 1) {
        return false;
    }
    $useId = $uses[0]['id'];
    // Keep an auditable history row. Released codes are outside the alphanumeric coupon namespace.
    discountWrite('UPDATE giftcodeconsumed SET code = ? WHERE id = ? AND id_user = ? AND code = ?',
        ["[released#$useId]" . $code, $useId, $userId, $code]);
    discountWrite('UPDATE discountsell SET usedDiscount = ? WHERE id = ? AND usedDiscount = ?',
        [(int) $coupon['usedDiscount'] - 1, $coupon['id'], $coupon['usedDiscount']]);
    clearSelectCache('discountsell');
    clearSelectCache('giftcodeconsumed');
    return true;
}

function releaseDiscountCode($code, $userId): void
{
    $receipt = &discountReceipt($code, $userId);
    if ($receipt && discountAtomic(static fn() => discountRestoreUse($code, $userId, $receipt))) {
        $receipt = null;
    }
}

function releaseOrderDiscount(string $table, $id, $userId): bool
{
    return discountAtomic(static function () use ($table, $id, $userId) {
        [$pk, $status, $field] = discountOrderFields($table);
        $row = discountLockedRows("SELECT * FROM $table WHERE $pk = ? AND id_user = ?", [$id, $userId])[0] ?? null;
        if (!$row || ($row['bottype'] ?? '') !== '' || !in_array($row[$status], ['Unsuccessful', 'failed'], true)) {
            return false;
        }
        $code = discountOrderCode($table, $row);
        if ($code === '') {
            return true;
        }
        $metadata = json_decode((string) $row[$field], true);
        if (!is_array($metadata) || !discountRestoreUse($code, $userId, $metadata)) {
            return false;
        }
        $metadata['released_discount_code'] = $code;
        unset($metadata['discount_code']);
        discountSaveMetadata($table, $id, $metadata, true);
        return true;
    });
}

// Return the historic target encoded by pre-id_payment installations.
function discountLegacyTarget($payload): ?array
{
    $parts = explode('|', (string) $payload);
    $type = match ($parts[0]) {
        'getconfigafterpay' => 'invoice',
        'getextenduser' => 'extend_user',
        'getextravolumeuser' => 'extra_user',
        'getextratimeuser' => 'extra_time_user',
        default => null,
    };
    if (!$type || count($parts) < 2) {
        return null;
    }
    $target = end($parts);
    [$name, $value] = $type === 'invoice' ? [$target, null] : array_pad(explode('%', $target, 2), 2, null);
    return $name === '' ? null : [$type === 'invoice' ? 'invoice' : 'service_other', strtolower($name), $type, $value];
}

function discountLegacyLinks($userId): array
{
    $links = [];
    foreach (discountLockedRows("SELECT id_order, id_invoice FROM payment_report WHERE id_user = ? AND id_invoice LIKE 'get%|%'", [$userId]) as $payment) {
        $target = discountLegacyTarget($payment['id_invoice']);
        if ($target) {
            $links[$target[0]][$target[1]][] = $payment['id_order'];
        }
    }
    return $links;
}

function discountCloseDraft(string $table, array $row): void
{
    [$pk, $status, , $closed] = discountOrderFields($table);
    discountWrite("UPDATE $table SET $status = ? WHERE $pk = ? AND id_user = ? AND $status = 'unpaid'",
        [$closed, $row[$pk], $row['id_user']]);
    clearSelectCache($table);
    if (discountOrderCode($table, $row) !== '' && !releaseOrderDiscount($table, $row[$pk], $row['id_user'])) {
        error_log('Coupon reservation needs reconciliation for ' . $table);
    }
}

function discountCancelDrafts($userId, ?int $cutoff = null): int
{
    return discountAtomic(static function () use ($userId, $cutoff) {
        $links = discountLegacyLinks($userId);
        $closed = 0;
        foreach (['invoice', 'service_other'] as $table) {
            [, $status] = discountOrderFields($table);
            $rows = discountLockedRows("SELECT * FROM $table WHERE id_user = ? AND $status = 'unpaid' AND id_payment IS NULL", [$userId]);
            foreach ($rows as $row) {
                if (($row['bottype'] ?? '') !== '' || isset($links[$table][strtolower((string) $row['username'])])) {
                    continue;
                }
                if ($cutoff !== null) {
                    $date = $table === 'invoice' ? (string) $row['time_sell'] : (string) $row['time'];
                    $timestamp = $table === 'invoice' ? (ctype_digit($date) ? (int) $date : 0) : discountOrderTimestamp($date);
                    if (!$timestamp || $timestamp >= $cutoff || discountOrderCode($table, $row) === '') {
                        continue;
                    }
                }
                discountCloseDraft($table, $row);
                ++$closed;
            }
        }
        return $closed;
    });
}

function cancelPendingGatewayOrders($id_user): void
{
    discountCancelDrafts($id_user);
}

function discountOrderTimestamp(string $date): int
{
    if (strlen($date) !== 19 || str_contains($date, "\0")) {
        return 0;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y/m/d H:i:s', $date);
    return $parsed && $parsed->format('Y/m/d H:i:s') === $date ? $parsed->getTimestamp() : 0;
}

function expireAbandonedDiscountOrders(int $cutoff): int
{
    global $pdo;
    $users = [];
    foreach ([
        "SELECT DISTINCT id_user FROM invoice WHERE Status = 'unpaid' AND id_payment IS NULL AND discount_code IS NOT NULL AND discount_code != '' AND time_sell < ?" => (string) $cutoff,
        "SELECT DISTINCT id_user FROM service_other WHERE status = 'unpaid' AND id_payment IS NULL AND value LIKE '%discount_code%' AND time < ?" => date('Y/m/d H:i:s', $cutoff),
    ] as $sql => $value) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$value]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $userId) {
            if ((string) $userId !== '') {
                $users[(string) $userId] = true;
            }
        }
    }
    $closed = 0;
    foreach (array_keys($users) as $userId) {
        $closed += discountCancelDrafts($userId, $cutoff);
    }
    return $closed;
}

function discountPaymentDraft(array $payment): ?array
{
    $orderId = $payment['id_order'];
    $userId = $payment['id_user'];
    $legacy = discountLegacyTarget($payment['id_invoice'] ?? '');
    $links = discountLegacyLinks($userId);
    $targets = [];
    foreach (['invoice', 'service_other'] as $table) {
        foreach (discountLockedRows("SELECT * FROM $table WHERE id_payment = ? LIMIT 2", [$orderId]) as $row) {
            $targets[] = [$table, $row];
        }
    }
    if (!$targets && $legacy) {
        [$table, $username, $type, $value] = $legacy;
        $matches = discountLockedRows("SELECT * FROM $table WHERE id_user = ? AND LOWER(username) = ? AND id_payment IS NULL", [$userId, $username]);
        foreach ($matches as $row) {
            if ($table === 'service_other') {
                $params = json_decode((string) $row['value'], true);
                $key = ['extend_user' => 'id_order', 'extra_user' => 'volume_value', 'extra_time_user' => 'day'][$type];
                if ($row['type'] !== $type || (string) ($params[$key] ?? '') !== $value || $value === '') {
                    continue;
                }
            }
            $targets[] = [$table, $row];
        }
    }
    if (count($targets) !== 1) {
        return null;
    }
    [$table, $row] = $targets[0];
    [, $status] = discountOrderFields($table);
    $name = strtolower((string) $row['username']);
    if ((string) $row['id_user'] !== (string) $userId || $row[$status] !== 'unpaid' || ($row['bottype'] ?? '') !== ''
        || ($row['id_payment'] !== null && (string) $row['id_payment'] !== (string) $orderId)
        || ($legacy && ($legacy[0] !== $table || $legacy[1] !== $name))
        || array_diff($links[$table][$name] ?? [], [$orderId])) {
        return null;
    }
    return $targets[0];
}

// The payment lock is shared with claimPaymentPaid. Only the winner can settle or expire.
function expirePendingPayment($orderId, $userId, $method, string $expected = 'Unpaid', string $terminal = 'expire', ?int $cutoff = null, ?array $verified = null): bool
{
    if (!in_array([$expected, $terminal], [['Unpaid', 'expire'], ['waiting', 'reject']], true)
        || (string) $orderId === '' || (string) $userId === '' || (string) $method === '') {
        return false;
    }
    return discountAtomic(static function () use ($orderId, $userId, $method, $expected, $terminal, $cutoff, $verified) {
        $payments = discountLockedRows('SELECT * FROM payment_report WHERE id_order = ? LIMIT 2', [$orderId]);
        if (count($payments) !== 1) {
            return false;
        }
        $payment = $payments[0];
        if (($payment['bottype'] ?? '') !== '' || (string) $payment['id_order'] !== (string) $orderId || (string) $payment['id_user'] !== (string) $userId
            || $payment['Payment_Method'] !== $method || $payment['payment_Status'] !== $expected) {
            return false;
        }
        if ($verified !== null && ($payment['id'] !== $verified['id'] || $payment['price'] !== $verified['price']
            || $payment['dec_not_confirmed'] !== $verified['dec_not_confirmed'])) {
            return false;
        }
        if ($cutoff !== null) {
            $date = discountOrderTimestamp((string) $payment['time']);
            if (!$date || $date >= $cutoff) {
                return false;
            }
        }
        $target = discountPaymentDraft($payment);
        discountWrite('UPDATE payment_report SET payment_Status = ? WHERE id_order = ? AND id_user = ? AND Payment_Method = ? AND payment_Status = ?',
            [$terminal, $orderId, $userId, $method, $expected]);
        clearSelectCache('payment_report');
        if ($target) {
            discountCloseDraft(...$target);
        }
        return true;
    });
}
