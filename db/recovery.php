<?php

// All three paths persist a reservation before a panel write. The panel APIs
// cannot prove that a *particular* renewal or quota change was applied. Keep
// the funds and discount reserved; never retry, refund or activate on age alone.
function mirzaReviewStalledDeliveries(?int $now = null): int
{
    global $pdo;
    $now ??= time();
    $cutoff = $now - 1800;
    $zone = new DateTimeZone('Asia/Tehran');
    $dateLimit = (new DateTimeImmutable('@' . $cutoff))->setTimezone($zone)->format('Y/m/d H:i:s');
    $reviewed = 0;

    // Unlocked scans are only hints. Recheck the state, relation and start
    // time under the same row locks and in the same order as settlement.
    $payments = $pdo->prepare("SELECT id, id_order FROM payment_report
        WHERE payment_Status IN ('processing','fulfilling') AND COALESCE(bottype,'') = '' AND at_updated <= ?");
    $payments->execute([$dateLimit]);
    foreach ($payments->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
        $reason = mirzaSettlementTransaction(static function () use ($candidate, $cutoff, $zone, $now) {
            $payment = mirzaPaymentLocked($candidate['id_order']);
            if (!$payment || $payment['id'] !== $candidate['id']
                || !in_array($payment['payment_Status'], ['processing', 'fulfilling'], true)) {
                return null;
            }
            $started = mirzaDeliveryTimestamp((string) $payment['at_updated'], $zone);
            if (!$started || $started > $cutoff) {
                return null;
            }
            $confirmed = $payment['payment_Status'] === 'processing';
            $expected = $confirmed ? 'unpaid' : 'processing';
            $target = mirzaPaymentTarget($payment, $expected);
            if ($target && $target['type'] !== 'topup') {
                mirzaTargetTransition($target + ['payment' => $payment], $expected, 'review');
            }
            mirzaPaymentTransition($payment, 'review');
            $reason = $confirmed ? 'confirmed-stalled' : 'panel-outcome-unknown';
            return sprintf('%s type=%s age_s=%d', $reason, $target['type'] ?? 'unmatched', $now - $started);
        });
        if ($reason !== null) {
            ++$reviewed;
            error_log('[payment] Manual review payment_report row ' . (int) $candidate['id'] . ' ' . $reason);
        }
    }

    // Wallet orders have no payment_report row. Only the local checkout paths
    // write processing with both payment fields NULL. Skip unrelated jobs.
    foreach (['invoice', 'service_other'] as $table) {
        $invoice = $table === 'invoice';
        [$key, $state, $time] = $invoice ? ['id_invoice', 'Status', 'time_sell'] : ['id', 'status', 'time'];
        $wallet = $pdo->prepare("SELECT $key FROM $table WHERE $state = 'processing'
            AND id_payment IS NULL AND payable_amount IS NULL AND $time <= ?");
        $wallet->execute([$invoice ? (string) $cutoff : $dateLimit]);
        foreach ($wallet->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $reason = mirzaSettlementTransaction(static function () use ($table, $key, $state, $time, $invoice, $id, $cutoff, $zone, $now) {
                $rows = mirzaSettlementRows("SELECT * FROM $table WHERE $key = ?", $id);
                $row = $rows[0] ?? null;
                if (count($rows) !== 1 || $row[$state] !== 'processing' || ($row['bottype'] ?? '') !== ''
                    || $row['id_payment'] !== null || $row['payable_amount'] !== null
                    || (!$invoice && !in_array($row['type'], ['extend_user', 'extra_user', 'extra_time_user', 'extends_not_user', 'extra_not_user'], true))) {
                    return null;
                }
                $date = (string) $row[$time];
                $started = $invoice ? (ctype_digit($date) ? (int) $date : 0) : mirzaDeliveryTimestamp($date, $zone);
                if (!$started || $started > $cutoff) {
                    return null;
                }
                if (!finishWalletOrder($table, $id, $row['id_user'], ['outcome_unknown' => true])) {
                    throw new RuntimeException('Stalled wallet order changed');
                }
                return sprintf('type=%s age_s=%d', $invoice ? 'buy' : $row['type'], $now - $started);
            });
            if ($reason !== null) {
                ++$reviewed;
                $ref = $invoice ? 'invoice hash=' . substr(hash('sha256', (string) $id), 0, 16) : 'service_other row ' . (int) $id;
                error_log('[payment] Manual review ' . $ref . ' panel-outcome-unknown ' . $reason);
            }
        }
    }
    return $reviewed;
}

function mirzaDeliveryTimestamp(string $date, DateTimeZone $zone): int
{
    if (strlen($date) !== 19 || str_contains($date, "\0")) {
        return 0;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y/m/d H:i:s', $date, $zone);
    return $parsed && $parsed->format('Y/m/d H:i:s') === $date ? $parsed->getTimestamp() : 0;
}
