<?php

/** MySQL 5.7-compatible polling queue. time_cron is the last successful read. */
final class NotificationScan
{
    private const LIMIT = 30;

    public function __construct(private PDO $pdo) {}

    /** Oldest attempted panel first, then oldest due invoice per panel, in round-robin order. */
    public function due(string $testName, int $now): array
    {
        $json = "(CASE WHEN JSON_VALID(i.notifctions) THEN i.notifctions ELSE '{}' END)";
        $success = "CAST(COALESCE(NULLIF(i.time_cron, ''), '0') AS SIGNED)";
        $retry = "CAST(JSON_EXTRACT($json, '$.monitor.retry_after') AS SIGNED)";
        $attempt = "COALESCE(CAST(JSON_EXTRACT($json, '$.monitor.attempt') AS SIGNED), $success)";
        $due = "COALESCE($retry, $success + 3600)";
        $eligible = "i.Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')
            AND i.name_product <> ? AND i.username <> ''
            AND (i.notifctions IS NULL OR i.notifctions = '' OR JSON_VALID(i.notifctions))";
        $from = "FROM invoice i JOIN user u ON u.id = i.id_user
            JOIN marzban_panel p ON p.name_panel = i.Service_location AND p.status = 'active'
            WHERE $eligible AND p.name_panel <> ''
            AND NOT EXISTS (SELECT 1 FROM marzban_panel p2 WHERE p2.name_panel = p.name_panel AND p2.id <> p.id)";

        // Limit both directory queries and returned invoices, even with many panels.
        $panels = $this->pdo->prepare("SELECT p.id,
            SUM(CASE WHEN $due <= CAST(? AS SIGNED) THEN 1 ELSE 0 END) AS todo
            $from GROUP BY p.id HAVING todo > 0 ORDER BY MAX($attempt), p.id LIMIT " . self::LIMIT);
        $panels->execute([$now, $testName]);
        $pending = $panels->fetchAll(PDO::FETCH_KEY_PAIR);
        $slots = [];
        while ($pending && count($slots) < self::LIMIT) {
            foreach ($pending as $panel => $count) {
                $slots[] = $panel;
                if (--$pending[$panel] < 1) unset($pending[$panel]);
                if (count($slots) === self::LIMIT) break;
            }
        }
        $rows = [];
        foreach (array_count_values($slots) as $panel => $limit) {
            $stmt = $this->pdo->prepare("SELECT i.*, p.id AS monitor_panel $from
                AND p.id = ? AND $due <= CAST(? AS SIGNED) ORDER BY $due, i.id_invoice LIMIT " . (int) $limit);
            $stmt->execute([$testName, $panel, $now]);
            $rows[$panel] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $batch = [];
        foreach ($slots as $panel) {
            if ($rows[$panel]) $batch[] = array_shift($rows[$panel]);
        }
        return $batch;
    }

    /** Claim before network I/O. Failed attempts retain the old successful timestamp. */
    public function begin(array &$invoice, int $now): bool
    {
        $flags = self::flags($invoice);
        $failures = min(5, max(0, (int) ($flags['monitor']['failures'] ?? 0)) + 1);
        $flags['monitor'] = ['attempt' => $now, 'failures' => $failures,
            'retry_after' => $now + min(3600, 300 * (2 ** ($failures - 1)))];
        return $this->save($invoice, $flags);
    }

    public function success(array &$invoice, int $now): bool
    {
        $flags = self::flags($invoice);
        unset($flags['monitor']);
        return $this->save($invoice, $flags, ['time_cron' => (string) $now]);
    }

    public static function flags(array $invoice): array
    {
        $decoded = json_decode((string) $invoice['notifctions'], true);
        return (is_array($decoded) ? $decoded : []) + ['volume' => false, 'time' => false];
    }

    /** A concurrent renewal, transfer, panel disable or other monitor wins over a stale response. */
    public function save(array &$invoice, array $flags, array $changes = []): bool
    {
        $changes['notifctions'] = json_encode($flags, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $fields = [];
        foreach ($changes as $column => $_) {
            if (!in_array($column, ['notifctions', 'time_cron', 'Status', 'uuid'], true)) {
                throw new LogicException('Invalid notification update');
            }
            $fields[] = $column . ' = ?';
        }
        $stmt = $this->pdo->prepare('UPDATE invoice SET ' . implode(', ', $fields) . "
            WHERE id_invoice=? AND id_user=? AND username=? AND Service_location=? AND Status=?
            AND COALESCE(notifctions,'')=? AND COALESCE(time_cron,'')=? AND COALESCE(uuid,'')=?
            AND EXISTS (SELECT 1 FROM marzban_panel p WHERE p.id=? AND p.name_panel=? AND p.status='active')");
        $stmt->execute([...array_values($changes), $invoice['id_invoice'], $invoice['id_user'], $invoice['username'],
            $invoice['Service_location'], $invoice['Status'], $invoice['notifctions'] ?? '', $invoice['time_cron'] ?? '',
            $invoice['uuid'] ?? '', $invoice['monitor_panel'], $invoice['Service_location']]);
        if ($stmt->rowCount() !== 1) return false;
        $invoice = $changes + $invoice;
        clearSelectCache('invoice');
        return true;
    }
}
