<?php

// Top-ups settle directly to paid. Service orders in processing (verified) or
// fulfilling (wallet reserved, panel outcome unknown) require review after a crash.
// Neither state can be claimed again by a callback, admin or cron worker.
function mirzaSettlementTransaction(callable $work)
{
    global $pdo;
    $outer = $pdo->inTransaction();
    if ($outer) {
        $pdo->exec('SAVEPOINT mirza_settlement');
    } else {
        $pdo->beginTransaction();
    }
    try {
        $result = $work();
        if ($outer) {
            $pdo->exec('RELEASE SAVEPOINT mirza_settlement');
        } else {
            $pdo->commit();
        }
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            if ($outer) {
                $pdo->exec('ROLLBACK TO SAVEPOINT mirza_settlement');
                $pdo->exec('RELEASE SAVEPOINT mirza_settlement');
            } else {
                $pdo->rollBack();
            }
        }
        throw $error;
    } finally {
        clearSelectCache();
    }
}

function mirzaSettlementRows(string $sql, $key): array
{
    global $pdo;
    if (!$pdo->inTransaction()) {
        throw new LogicException('Payment lock requires an active transaction');
    }
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $stmt = $pdo->prepare($sql . ' LIMIT 2' . $lock);
    $stmt->execute([(string) $key]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function mirzaPaymentLocked($orderId): ?array
{
    // id_order is indexed, but not unique. Do not select one of several
    // matching orders, including collisions across bot or owner boundaries.
    if ((!is_string($orderId) && !is_int($orderId)) || trim((string) $orderId) === '') {
        return null;
    }
    $rows = mirzaSettlementRows('SELECT * FROM payment_report WHERE id_order = ?', $orderId);
    if (count($rows) !== 1 || (string) $rows[0]['id_order'] !== (string) $orderId
        || ($rows[0]['bottype'] ?? '') !== '') {
        return null;
    }
    return $rows[0];
}

// Read without locking before contacting a provider. The claim later
// rechecks this same row, owner, amount and reference under a write lock.
function mirzaGatewayOrder(string $method, $key, bool $byReference = false): ?array
{
    global $pdo;
    if ((!is_string($key) && !is_int($key)) || trim((string) $key) === '') {
        return null;
    }
    $key = (string) $key;
    if ($byReference) {
        $legacy = $method === 'variza' ? ' OR id_invoice = ?' : '';
        $stmt = $pdo->prepare("SELECT * FROM payment_report WHERE Payment_Method = ?
            AND (dec_not_confirmed = ?$legacy) LIMIT 2");
        $stmt->execute($legacy ? [$method, $key, $key] : [$method, $key]);
    } else {
        $stmt = $pdo->prepare('SELECT * FROM payment_report WHERE id_order = ? LIMIT 2');
        $stmt->execute([$key]);
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1 || $rows[0]['Payment_Method'] !== $method || ($rows[0]['bottype'] ?? '') !== '') {
        return null;
    }
    $row = $rows[0];
    if (!$byReference) {
        return (string) $row['id_order'] === $key ? $row : null;
    }
    $stored = (string) ($row['dec_not_confirmed'] ?? '');
    if ($stored === '' && $method === 'variza' && !in_array($key, ['none', '0'], true)) {
        $stored = (string) ($row['id_invoice'] ?? '');
    }
    return $stored === $key ? $row : null;
}

function mirzaRecordGatewayResult(array $payment, array $response): void
{
    global $pdo;
    $stmt = $pdo->prepare("UPDATE payment_report SET dec_not_confirmed = ?
        WHERE id = ? AND id_order = ? AND id_user = ? AND Payment_Method = ?
          AND payment_Status = 'paid' AND (bottype IS NULL OR bottype = '')");
    $stmt->execute([json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        $payment['id'], $payment['id_order'], $payment['id_user'], $payment['Payment_Method']]);
    clearSelectCache('payment_report');
}

function mirzaSettlementAmount($value): int
{
    // Historical prices are stored as varchar and wallet units are integers.
    if (!is_scalar($value) || !preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', (string) $value)) {
        return 0;
    }
    return checkoutAmount($value) ?? 0;
}

// Pre-link wallet deposits used two zeroed checkout fields. Never interpret
// any other legacy payload or a linked purchase as a deposit.
function mirzaLegacyManualDeposit(array $payment): bool
{
    return ($payment['id_invoice'] ?? null) === '0|0'
        && in_array($payment['Payment_Method'] ?? null, ['cart to cart', 'arze digital offline'], true)
        && in_array($payment['payment_Status'] ?? null, ['waiting', 'processing'], true);
}

function mirzaPaymentTarget(array $payment, string $expected = 'unpaid'): ?array
{
    $order = $payment['id_order'];
    $invoices = mirzaSettlementRows('SELECT * FROM invoice WHERE id_payment = ?', $order);
    $services = mirzaSettlementRows('SELECT * FROM service_other WHERE id_payment = ?', $order);
    $invoice = $invoices[0] ?? null;
    $service = $services[0] ?? null;
    $target = $invoice ?? $service;
    $owner = (string) $payment['id_user'];
    $original = null;
    $params = [];
    $type = 'topup';
    $price = 0;
    $legacy = (string) ($payment['id_invoice'] ?? '');
    if (!$target) {
        // Older Variza callbacks identified a deposit by its slug. A missing
        // legacy service link must never turn a purchase into a wallet top-up.
        if (!mirzaLegacyManualDeposit($payment) && !in_array($legacy, ['', 'none'], true) &&
            ($payment['Payment_Method'] !== 'variza' || str_contains($legacy, '|'))) {
            return null;
        }
        return compact('type', 'invoice', 'service', 'original', 'params', 'price');
    }
    $price = mirzaSettlementAmount($invoice ? $invoice['price_product'] : $service['price']);
    $payable = $target['payable_amount'] ?? '';
    if (count($invoices) + count($services) !== 1 || (string) $target['id_payment'] !== (string) $order
        || (string) $target['id_user'] !== $owner || ($target['bottype'] ?? '') !== ''
        || ($invoice ? $invoice['Status'] : $service['status']) !== $expected
        || !$price || trim((string) $target['username']) === ''
        || ($payable !== '' && mirzaSettlementAmount($payable) !== mirzaSettlementAmount($payment['price']))) {
        return null;
    }
    // Panel operations also look up invoices by username.
    $matches = mirzaSettlementRows('SELECT * FROM invoice WHERE username = ?', $target['username']);
    if (count($matches) !== 1 || $matches[0]['username'] !== $target['username']
        || (string) $matches[0]['id_user'] !== $owner || ($matches[0]['bottype'] ?? '') !== '') {
        return null;
    }
    if ($invoice) {
        $type = 'buy';
    } else {
        $type = $service['type'];
        $original = $matches[0];
        $params = json_decode($service['value'], true);
        if (!is_array($params) || !in_array($type, ['extend_user', 'extra_user', 'extra_time_user'], true)
            || !in_array($original['Status'], ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true)
            || (isset($params['id_invoice']) && (string) $params['id_invoice'] !== (string) $original['id_invoice'])) {
            return null;
        }
    }
    if (str_contains($legacy, '|')) {
        $reference = discountLegacyTarget($legacy);
        $value = match ($type) {
            'buy' => null,
            'extend_user' => $params['id_order'] ?? null,
            'extra_user' => $params['volume_value'] ?? null,
            'extra_time_user' => $params['day'] ?? null,
        };
        if (!$reference || $reference[1] !== strtolower($target['username'])
            || $reference[2] !== ($invoice ? 'invoice' : $type) || (string) $value !== (string) $reference[3]) {
            return null;
        }
    }
    return compact('type', 'invoice', 'service', 'original', 'params', 'price');
}

function mirzaPaymentTransition(array $payment, string $next): void
{
    global $pdo;
    $stmt = $pdo->prepare("UPDATE payment_report SET payment_Status = ?, at_updated = ?
        WHERE id = ? AND id_order = ? AND id_user = ? AND Payment_Method = ?
        AND payment_Status = ? AND (bottype IS NULL OR bottype = '')");
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
    $stmt->execute([$next, $now->format('Y/m/d H:i:s'), $payment['id'], $payment['id_order'],
        $payment['id_user'], $payment['Payment_Method'], $payment['payment_Status']]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Payment transition lost its lock');
    }
    if ($next === 'review') {
        error_log('[payment] Manual review required for payment_report row ' . (int) $payment['id']);
    }
}

function mirzaTargetTransition(array $ctx, string $previous, string $next): void
{
    global $pdo;
    $payment = $ctx['payment'];
    if ($ctx['invoice']) {
        $stmt = $pdo->prepare("UPDATE invoice SET Status = ? WHERE id_invoice = ? AND id_user = ?
            AND id_payment = ? AND Status = ? AND (bottype IS NULL OR bottype = '')");
        $stmt->execute([$next, $ctx['invoice']['id_invoice'], $payment['id_user'], $payment['id_order'], $previous]);
    } else {
        $stmt = $pdo->prepare("UPDATE service_other SET status = ?, output = ?
            WHERE id = ? AND id_user = ? AND id_payment = ? AND status = ?");
        $stmt->execute([$next, json_encode(['status' => $next]), $ctx['service']['id'],
            $payment['id_user'], $payment['id_order'], $previous]);
    }
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Payment target changed');
    }
    if (in_array($next, ['Unsuccessful', 'failed'], true)
        && !empty($ctx['invoice']['discount_code'] ?? $ctx['params']['discount_code'] ?? null)) {
        $released = releaseOrderDiscount($ctx['invoice'] ? 'invoice' : 'service_other',
            $ctx['invoice']['id_invoice'] ?? $ctx['service']['id'], $payment['id_user']);
        if (!$released) {
            throw new RuntimeException('Discount reservation requires review');
        }
    }
}


// A pure calculation shared by the settlement and the post-commit messages.
// Preserve the gateway-specific settings and their existing rounding rules.
function mirzaPaymentCashback(array $payment): int
{
    $key = match ($payment['Payment_Method']) {
        'cart to cart', 'arze digital offline' => 'chashbackcart',
        'Star Telegram' => 'chashbackstar',
        'zarinpal' => 'chashbackzarinpal',
        'aqayepardakht' => 'chashbackaqaypardokht',
        'plisio' => 'chashbackplisio',
        'nowpayment' => 'cashbacknowpayment',
        'Currency Rial 1', 'Currency Rial 3' => 'chashbackiranpay1',
        'Currency Rial 2' => 'chashbackiranpay2',
        'AbanGateway' => 'chashbackiranpay4',
        'variza' => 'chashbackvariza',
        default => null,
    };
    if ($key === null) return 0;
    $truncate = in_array($payment['Payment_Method'], ['variza', 'AbanGateway'], true);
    $rate = $truncate ? getPaySettingValue($key, '0') : config_get('pay', $key, '0');
    if (!is_numeric($rate) || !is_finite((float) $rate) || $rate <= 0 || $rate > 100) return 0;
    if ($truncate) return (int) ((int) $payment['price'] * (int) $rate / 100);
    return (int) round($payment['price'] * $rate / 100);
}

function mirzaSettlementContext(array $payment): ?array
{
    $target = mirzaPaymentTarget($payment);
    if (!$target) return null;
    $owners = mirzaSettlementRows('SELECT * FROM user WHERE id = ?', $payment['id_user']);
    $paid = mirzaSettlementAmount($payment['price']);
    if (!$paid || count($owners) !== 1 || (string) $owners[0]['id'] !== (string) $payment['id_user']
        || !in_array((string) ($owners[0]['bottype'] ?? ''), ['', '0'], true)) return null;
    $owner = $owners[0];
    return $target + compact('payment', 'owner', 'paid');
}

// Keep only a one-use notification for this request. A paid row alone never
// authorizes a message or another credit. Recheck it after any outer commit
// (Stars and receipt review can roll back after a successful inner claim).
function mirzaTopupNotice(array $payment, ?array $context = null): ?array
{
    global $pdo;
    static $notices;
    $notices ??= new WeakMap();
    $notices[$pdo] ??= new ArrayObject();
    $order = $payment['id_order'];
    if ($context !== null) {
        $notices[$pdo][$order] = $context;
        return null;
    }
    $ctx = $notices[$pdo][$order] ?? null;
    unset($notices[$pdo][$order]);
    if (!$ctx || $payment['payment_Status'] !== 'paid') return null;
    foreach (['id', 'id_order', 'id_user', 'price', 'Payment_Method'] as $field) {
        if ($payment[$field] !== $ctx['payment'][$field]) return null;
    }
    $ctx['payment'] = $payment;
    return $ctx;
}

// Reserve service funds before any external operation. Never turn a lost
// service link or an old interrupted payment into a new wallet deposit.
function mirzaBeginDelivery($orderId): ?array
{
    return mirzaSettlementTransaction(static function () use ($orderId) {
        $payment = mirzaPaymentLocked($orderId);
        if (!$payment) return null;
        $notice = mirzaTopupNotice($payment);
        if ($notice || $payment['payment_Status'] !== 'processing') return $notice;
        $ctx = mirzaSettlementContext($payment);
        if (!$ctx || $ctx['type'] === 'topup') {
            mirzaPaymentTransition($payment, 'review');
            return null;
        }
        $owner = $ctx['owner'];
        $paid = $ctx['paid'];
        $remainder = $ctx['price'] - $paid;
        if ($remainder > 0 && !deductBalance($owner, $remainder)) {
            addBalance($owner['id'], $paid);
            mirzaTargetTransition($ctx, 'unpaid', $ctx['invoice'] ? 'Unsuccessful' : 'failed');
            mirzaPaymentTransition($payment, 'paid');
            $ctx['type'] = 'insufficient';
            return $ctx;
        }
        if ($remainder < 0) {
            addBalance($owner['id'], -$remainder);
        }
        mirzaTargetTransition($ctx, 'unpaid', 'processing');
        mirzaPaymentTransition($payment, 'fulfilling');
        return $ctx;
    });
}

function mirzaFinishDelivery(array $ctx, string $outcome, ?array &$commission = null): bool
{
    $commission = null;
    if (!in_array($outcome, ['success', 'failed', 'review'], true)) {
        throw new LogicException('Invalid delivery outcome');
    }
    return mirzaSettlementTransaction(static function () use ($ctx, $outcome, &$commission) {
        $payment = mirzaPaymentLocked($ctx['payment']['id_order']);
        if (!$payment || $payment['payment_Status'] !== 'fulfilling') {
            return false;
        }
        $target = mirzaPaymentTarget($payment, 'processing');
        foreach (['id', 'id_user', 'Payment_Method', 'price'] as $field) {
            if ($payment[$field] !== $ctx['payment'][$field]) {
                return false;
            }
        }
        if (!$target || $target['type'] !== $ctx['type'] || $target['price'] !== $ctx['price']
            || ($target['invoice']['id_invoice'] ?? null) !== ($ctx['invoice']['id_invoice'] ?? null)
            || ($target['service']['id'] ?? null) !== ($ctx['service']['id'] ?? null)
            || ($target['original']['id_invoice'] ?? null) !== ($ctx['original']['id_invoice'] ?? null)
            || $target['params'] !== $ctx['params']) {
            mirzaPaymentTransition($payment, 'review');
            return false;
        }
        $next = match ($outcome) {
            'success' => $target['invoice'] ? 'active' : 'paid',
            'failed' => $target['invoice'] ? 'Unsuccessful' : 'failed',
            'review' => 'review',
        };
        mirzaTargetTransition($ctx, 'processing', $next);
        if ($outcome === 'success') {
            if ($target['type'] === 'buy') {
                $commission = mirzaSettleReferral($target['invoice'], 'gateway');
            }
            $reward = mirzaPaymentCashback($payment);
            if ($reward > 0) addBalance($payment['id_user'], $reward);
        } elseif ($outcome === 'failed') {
            // The entire order price (provider payment plus wallet debit)
            // is credited only after a definite refusal by the provider.
            addBalance($payment['id_user'], $ctx['price']);
        }
        mirzaPaymentTransition($payment, $outcome === 'review' ? 'review' : 'paid');
        return $outcome !== 'review';
    });
}

function mirzaDeliveryOutcome($result, ?string $expectedUsername = null): string
{
    if (!is_array($result) || !empty($result['outcome_unknown'])) {
        return 'review';
    }
    $status = $result['status'] ?? null;
    if ($status === false || $status === 'Unsuccessful') {
        return empty($result['username']) ? 'failed' : 'review';
    }
    if ($expectedUsername !== null && ($result['username'] ?? '') !== $expectedUsername) {
        return 'review';
    }
    return ($status === true || $status === 'successful') ? 'success' : 'review';
}

// A thrown transport error and an incomplete reply are not evidence of
// failure. Keep the reservation until the panel and ledger can be reconciled.
function mirzaDeliver(array $ctx, callable $operation, ?array &$commission = null): ?array
{
    global $textbotlang, $keyboard;
    try {
        $result = $operation();
        $outcome = mirzaDeliveryOutcome($result, $ctx['invoice']['username'] ?? null);
    } catch (Throwable $error) {
        $outcome = 'review';
    }
    if (!mirzaFinishDelivery($ctx, $outcome, $commission)) {
        notifyPanelReview($ctx['owner']['id']);
        return null;
    }
    if ($outcome === 'failed') {
        sendmessage($ctx['owner']['id'], $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
        sendmessage($ctx['owner']['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'],
            number_format($ctx['price'])), $keyboard, 'HTML');
        error_log('[payment] Delivery refused and refunded to wallet for payment_report row ' . (int) $ctx['payment']['id']);
        return null;
    }
    return $result;
}
