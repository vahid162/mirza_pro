<?php

// Serialise actual panel mutations, including admin/API renewals that do not
// take the Telegram user's lock. No SQL transaction spans a panel request.
function mirzaServiceMutation(PDO $db, string $username, callable $work, $busy)
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return $work(); // offline SQLite fixtures
    }
    $name = 'mirza:service:' . substr(hash('sha256', strtolower(trim($username))), 0, 48);
    $lock = $db->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$name]);
    if ((int) $lock->fetchColumn() !== 1) return $busy;
    try {
        clearSelectCache('invoice');
        clearSelectCache('marzban_panel');
        return $work();
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
    }
}

final class AutomaticRemoval
{
    // Match the existing settings. Refuse missing dates and invalid thresholds
    // rather than coercing them to epoch zero or a zero-day grace period.
    public static function reason(array $setting, array $panel, array $account, int $now): ?string
    {
        $flags = json_decode($setting['cron_status'] ?? '', true);
        $status = $account['status'] ?? '';
        if (!empty($account['error']) || !empty($account['outcome_unknown'])
            || !in_array($status, ['limited', 'expired'], true)) return null;
        $days = $setting['removedayc'] ?? '';
        $expire = $account['expire'] ?? null;
        if (in_array($flags['remove'] ?? null, [true, 1, '1'], true) && ctype_digit((string) $days)
            && is_numeric($expire) && $expire > 0 && $expire <= $now - (int) $days * 86400) {
            return 'removeTime';
        }
        $days = $setting['cronvolumere'] ?? '';
        $online = $account['online_at'] ?? '';
        if (!in_array($flags['remove_volume'] ?? null, [true, 1, '1'], true) || !ctype_digit((string) $days)
            || $status !== 'limited' || !in_array($panel['type'], ['marzban', 'x-ui_single'], true)
            || ($account['data_limit_reset'] ?? null) !== 'no_reset'
            || !is_numeric($account['data_limit'] ?? null) || $account['data_limit'] <= 0
            || !is_numeric($account['used_traffic'] ?? null) || $account['used_traffic'] < $account['data_limit']
            || !is_string($online) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/D', $online)) {
            return null;
        }
        $date = date_parse($online);
        if ($date['error_count'] || $date['warning_count']) return null;
        $seen = strtotime($online);
        return $seen > 0 && $seen < $now && $seen <= $now - (int) $days * 86400 ? 'removevolume' : null;
    }

    private static function change(PDO $db, array $invoice, array $panel, string $from, string $to): bool
    {
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $db->beginTransaction();
        try {
            // Several legacy paths address services by username alone. Never
            // guess between duplicate invoices or differently cased accounts.
            $q = $db->prepare('SELECT id_invoice,id_user,username,Service_location,Status,bottype
                FROM invoice WHERE username=? LIMIT 2' . $lock);
            $q->execute([$invoice['username']]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== 1 || $rows[0]['Status'] !== $from || ($rows[0]['bottype'] ?? '') !== '') return false;
            foreach (['id_invoice', 'id_user', 'username', 'Service_location'] as $field) {
                if ($rows[0][$field] !== $invoice[$field]) return false;
            }
            $q = $db->prepare('SELECT id FROM user WHERE id=? LIMIT 2' . $lock);
            $q->execute([$invoice['id_user']]);
            $owners = $q->fetchAll(PDO::FETCH_COLUMN);
            if (count($owners) !== 1 || (string) $owners[0] !== (string) $invoice['id_user']) return false;
            $q = $db->prepare('SELECT id,name_panel,code_panel,type,status,url_panel FROM marzban_panel WHERE name_panel=? LIMIT 2' . $lock);
            $q->execute([$invoice['Service_location']]);
            $panels = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($panels) !== 1) return false;
            foreach ($panels[0] as $field => $value) {
                if ($value !== ($panel[$field] ?? null)) return false;
            }
            $q = $db->prepare("SELECT id FROM service_other WHERE username=?
                AND (status IN ('processing','review','pending','unpaid','fulfilling')
                OR output IN ('destination_review','source_cleanup_pending')) LIMIT 1" . $lock);
            $q->execute([$invoice['username']]);
            if ($q->fetchColumn() !== false) return false;
            $q = $db->prepare("UPDATE invoice SET Status=? WHERE id_invoice=? AND id_user=? AND username=?
                AND Service_location=? AND Status=? AND COALESCE(bottype,'')=''");
            $q->execute([$to, $invoice['id_invoice'], $invoice['id_user'], $invoice['username'],
                $invoice['Service_location'], $from]);
            if ($q->rowCount() !== 1) return false;
            $db->commit();
            clearSelectCache('invoice');
            return true;
        } finally {
            if ($db->inTransaction()) $db->rollBack();
        }
    }

    // 'review' is durable before dispatch. A crash or uncertain result cannot
    // trigger another removal. Only a confirmed delete followed by an explicit
    // missing-account response authorises local finalisation and notification.
    public static function attempt(PDO $db, $manager, array $invoice, array $panel, array $owner, string $reason): bool
    {
        $ref = substr(hash('sha256', (string) $invoice['id_invoice']), 0, 16);
        $reserved = false;
        $finished = false;
        try {
            if ($db->inTransaction() || ($panel['status'] ?? null) !== 'active'
                || trim((string) $invoice['id_invoice']) === '' || trim((string) $panel['name_panel']) === ''
                || !in_array($reason, ['removeTime','removevolume'], true)
                || $panel['name_panel'] !== $invoice['Service_location']
                || (string) $owner['id'] !== (string) $invoice['id_user']
                || !preg_match('/^[1-9][0-9]*$/D', (string) $invoice['id_user'])
                || ($invoice['bottype'] ?? '') !== '' || trim((string) $invoice['username']) === ''
                || !in_array($invoice['Status'], ['active','end_of_time','end_of_volume','sendedwarn','send_on_hold'], true)) {
                return false;
            }
            $name = $invoice['username'];
            $location = $invoice['Service_location'];
            $finished = mirzaServiceMutation($db, $name, static function () use (
                $db, $manager, $invoice, $panel, $reason, $name, $location, &$reserved
            ) {
                $latest = $manager->DataUser($location, $name);
                if (!is_array($latest) || ($latest['username'] ?? null) !== $name
                    || self::reason(config_all('setting', true), $panel, $latest, time()) !== $reason) return false;
                if (!self::change($db, $invoice, $panel, $invoice['Status'], 'review')) return false;
                $reserved = true;
                $ack = $manager->RemoveUser($location, $name);
                if (!is_array($ack) || ($ack['status'] ?? null) !== 'successful'
                    || !empty($ack['outcome_unknown']) || !empty($ack['error'])
                    || (isset($ack['username']) && $ack['username'] !== $name)) return false;
                $read = $manager->DataUser($location, $name);
                if (!is_array($read) || ($read['status'] ?? null) !== 'Unsuccessful'
                    || ($read['msg'] ?? null) !== 'User not found' || !empty($read['outcome_unknown']) || !empty($read['error'])) return false;
                return self::change($db, $invoice, $panel, 'review', $reason);
            }, false);
            return $finished;
        } catch (Throwable $e) {
            return false;
        } finally {
            if (!$finished) {
                $label = $reserved ? '[payment] Manual review' : 'Automatic removal skipped';
                error_log("$label invoice hash=$ref reason=$reason");
            }
        }
    }
}
