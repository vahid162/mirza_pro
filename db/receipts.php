<?php
require_once __DIR__ . '/settlement.php';
require_once __DIR__ . '/checkouts.php';
require_once __DIR__ . '/discount_reservations.php';

/** Main-bot receipts reviewed by the administrator, seller or auto-confirm job. */
final class ReceiptReview
{
    public static function amount(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) return null;
        if (!preg_match('/^[0-9]{1,10}$/D', (string) $value)) return null;
        $amount = (int) $value;
        return $amount > 0 && $amount <= 2147483647 ? $amount : null;
    }

    /** Bind a later amount or note to exactly the receipt seen by this reviewer. */
    public static function fingerprint(array $row): string
    {
        return hash('sha256', serialize([
            (string) $row['id'], (string) $row['id_order'], (string) $row['id_user'], $row['Payment_Method'],
            (string) $row['price'], $row['payment_Status'], $row['at_updated'], $row['dec_not_confirmed'],
            $row['id_invoice'] ?? null,
        ]));
    }

    private static function transaction(string $order, string $expected, callable $action): ?array
    {
        if ($order === '' || strlen($order) > 80) return null;
        try {
            $result = checkoutTransaction(static function () use ($order, $expected, $action) {
                $row = mirzaPaymentLocked($order);
                if (!$row || $row['payment_Status'] !== $expected
                    || !in_array($row['Payment_Method'], ['cart to cart', 'arze digital offline'], true)
                    || self::amount($row['price']) === null || !preg_match('/^[1-9][0-9]*$/D', (string) $row['id_user'])) {
                    return false;
                }
                $owners = mirzaSettlementRows('SELECT id, bottype FROM user WHERE id = ?', $row['id_user']);
                if (count($owners) !== 1 || (string) $owners[0]['id'] !== (string) $row['id_user']
                    || !in_array((string) ($owners[0]['bottype'] ?? ''), ['', '0'], true)) {
                    return false;
                }
                return $action($row) ?? false;
            });
            return $result ?: null;
        } catch (Throwable $e) {
            error_log('Receipt review failed (' . get_class($e) . ')');
            return null;
        }
    }

    private static function waitingRow(string $order, callable $action): ?array
    {
        return self::transaction($order, 'waiting', static function ($row) use ($action) {
            $target = mirzaPaymentTarget($row);
            if (!$target) return null;
            $row['linked'] = $target['type'] !== 'topup';
            return $action($row);
        });
    }

    public static function waiting(string $order): ?array
    {
        return self::waitingRow($order, static fn($row) => $row);
    }

    public static function needsPurchaseReview(array $row): bool
    {
        global $pdo;
        if ($row['linked']) return false;
        $check = $pdo->prepare("SELECT 1 FROM payment_report p WHERE p.id_user = ? AND p.payment_Status = 'waiting'
            AND (p.bottype IS NULL OR p.bottype = '') AND (EXISTS (SELECT 1 FROM invoice i WHERE i.id_payment = p.id_order AND i.id_user=p.id_user)
            OR EXISTS (SELECT 1 FROM service_other s WHERE s.id_payment = p.id_order AND s.id_user=p.id_user)) LIMIT 1");
        $check->execute([$row['id_user']]);
        return (bool) $check->fetchColumn();
    }

    private static function record(array $row, string $status, string $entry, ?int $amount = null): ?array
    {
        global $pdo;
        $history = ($row['dec_not_confirmed'] ?? '') . (($row['dec_not_confirmed'] ?? '') === '' ? '' : "\n") . $entry;
        if (strlen($history) > 65535) return null;
        $stmt = $pdo->prepare('UPDATE payment_report SET payment_Status=?, price=?, dec_not_confirmed=?
            WHERE id=? AND id_order=? AND id_user=? AND Payment_Method=? AND payment_Status=?');
        $stmt->execute([$status, $amount ?? $row['price'], $history, $row['id'], $row['id_order'],
            $row['id_user'], $row['Payment_Method'], $row['payment_Status']]);
        if ($stmt->rowCount() !== 1) return null;
        $row['dec_not_confirmed'] = $history;
        $row['payment_Status'] = $status;
        $row['price'] = (string) ($amount ?? $row['price']);
        return $row;
    }

    /** Commit the claim before DirectPayment performs any remote work. */
    public static function claim(array $candidate, string $entry = '', bool $manual = false): bool
    {
        return self::waitingRow($candidate['id_order'], static function ($row) use ($candidate, $entry, $manual) {
            // This compatibility path requires an explicit reviewer action.
            if (!$manual && mirzaLegacyManualDeposit($row)) return null;
            if (self::fingerprint($row) !== self::fingerprint($candidate)
                || (isset($candidate['linked']) && $row['linked'] !== $candidate['linked'])) return null;
            // Record the review under the same lock before the claim can
            // finalize a top-up. A failed claim rolls back the note as well.
            if ($entry !== '' && !self::record($row, 'waiting', $entry)) return null;
            if (!claimPaymentPaid($row['id_order'], $row['Payment_Method'], $row['id_user'], 'waiting')) return null;
            return $row;
        }) !== null;
    }

    /** Changed amounts are wallet-only. Never start, detach or delete a linked purchase. */
    public static function credit(array $candidate, int $amount, string $entry): ?array
    {
        if (self::amount($amount) === null) return null;
        return self::waitingRow($candidate['id_order'], static function ($row) use ($candidate, $amount, $entry) {
            if ($row['linked'] || !empty($candidate['linked']) || self::fingerprint($row) !== self::fingerprint($candidate)
                || (int) $row['price'] === $amount) return null;
            $paid = self::record($row, 'paid', $entry, $amount);
            if (!$paid) return null;
            addBalance($row['id_user'], $amount);
            return $paid;
        });
    }

    public static function reject(string $order, string $entry, ?string $method = null): ?array
    {
        return self::waitingRow($order, static function ($row) use ($entry, $method) {
            if ($method !== null && $row['Payment_Method'] !== $method) return null;
            $payment = self::record($row, 'reject', $entry);
            if ($payment && $row['linked']) {
                $draft = discountPaymentDraft($row);
                if (!$draft) return null;
                discountCloseDraft(...$draft);
            }
            return $payment;
        });
    }

    public static function append(string $order, string $status, string $fingerprint, string $entry): ?array
    {
        if (!in_array($status, ['paid', 'reject'], true) || trim($entry) === '') return null;
        return self::transaction($order, $status, static function ($row) use ($status, $fingerprint, $entry) {
            if (self::fingerprint($row) !== $fingerprint) return null;
            return self::record($row, $status, $entry);
        });
    }

    public static function cashback(array $row): int
    {
        // Post-commit notification only. Settlement already credited the reward.
        return mirzaPaymentCashback($row);
    }
}
