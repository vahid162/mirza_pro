<?php

declare(strict_types=1);

function mirzaCronKnownUser(mixed $result, string $username): bool
{
    return is_array($result)
        && ($result['username'] ?? null) === $username
        && in_array($result['status'] ?? null, ['active', 'disabled'], true)
        && empty($result['outcome_unknown']) && empty($result['error']);
}

function mirzaCronSyncInvoice(PDO $pdo, ManagePanel $manager, array $invoice, string $request): bool
{
    $username = (string) $invoice['username'];
    $name = (string) $invoice['Service_location'];
    if (trim($name) === '' || trim($username) === '') {
        return false;
    }
    $panel = $pdo->prepare('SELECT id, name_panel, type, status FROM marzban_panel WHERE name_panel = ? LIMIT 2');
    $panel->execute([$name]);
    $rows = $panel->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1 || $rows[0]['name_panel'] !== $name || $rows[0]['status'] !== 'active' || empty($rows[0]['type'])) {
        return false;
    }
    $source = $rows[0];
    $driver = PanelRegistry::driver($source['type'], $manager);
    if (!$driver) {
        return false;
    }
    clearSelectCache('marzban_panel');
    $current = $manager->DataUser($name, $username);
    if (!mirzaCronKnownUser($current, $username)) {
        return false;
    }
    $guard = 'id_invoice = ? AND id_user = ? AND username = ? AND Service_location = ? AND Status = ?
        AND EXISTS (SELECT 1 FROM user WHERE id = ? AND checkstatus = ?)
        AND EXISTS (SELECT 1 FROM marzban_panel WHERE id = ? AND name_panel = ? AND type = ? AND status = ?)';
    $expected = [$invoice['id_invoice'], $invoice['id_user'], $username, $name, $invoice['Status'],
        $invoice['id_user'], $request, $source['id'], $name, $source['type'], 'active'];
    $desired = $request === '1' ? 'active' : 'disabled';
    if ($current['status'] !== $desired) {
        // A panel lookup can take seconds. Recheck the request and target before acting.
        $check = $pdo->prepare("SELECT 1 FROM invoice WHERE $guard");
        $check->execute($expected);
        if (!$check->fetchColumn()) {
            return false;
        }
        // Use the verified state to request the intended direction. A second read
        // inside Change_status could otherwise invert a concurrent panel change.
        $changed = $driver->changeStatus([
            'DataUserOut' => $current,
            'name_panel' => $name,
            'username' => $username,
            'Get_Data_Panel' => $source,
        ]);
        if (!is_array($changed) || ($changed['status'] ?? null) !== 'successful'
            || !empty($changed['error']) || !empty($changed['outcome_unknown'])) {
            return false;
        }
        // Some drivers report success without verifying the actual panel response.
        $observed = $manager->DataUser($name, $username);
        if (!mirzaCronKnownUser($observed, $username) || $observed['status'] !== $desired) {
            return false;
        }
    }
    $stmt = $pdo->prepare("UPDATE invoice SET Status = ? WHERE $guard");
    $stmt->execute([$request === '1' ? 'active' : 'disablebyadmin', ...$expected]);
    clearSelectCache('invoice');
    return $stmt->rowCount() === 1;
}

function mirzaCronSyncAccounts(PDO $pdo, ManagePanel $manager, string $request): void
{
    $eligible = match ($request) {
        '1' => "Status = 'disablebyadmin'",
        '2' => "Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')",
    };
    $random = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'RANDOM()' : 'RAND()';
    $users = $pdo->prepare("SELECT id FROM user WHERE checkstatus = ? ORDER BY $random LIMIT 10");
    $users->execute([$request]);
    $invoices = $pdo->prepare("SELECT id_invoice, id_user, username, Service_location, Status FROM invoice
        WHERE id_user = ? AND $eligible ORDER BY $random LIMIT 10");
    $complete = $pdo->prepare("UPDATE user SET checkstatus = '0' WHERE id = ? AND checkstatus = ?
        AND NOT EXISTS (SELECT 1 FROM invoice WHERE id_user = ? AND $eligible)");
    $unresolved = 0;
    foreach ($users->fetchAll(PDO::FETCH_COLUMN) as $owner) {
        $invoices->execute([$owner]);
        $pending = false;
        foreach ($invoices->fetchAll(PDO::FETCH_ASSOC) as $invoice) {
            try {
                if (mirzaCronSyncInvoice($pdo, $manager, $invoice, $request)) {
                    continue;
                }
            } catch (Throwable $e) {
                // Leave this request pending and continue with the other users.
            }
            $pending = true;
            ++$unresolved;
        }
        if (!$pending) {
            $complete->execute([$owner, $request, $owner]);
            clearSelectCache('user');
        }
    }
    if ($unresolved) {
        throw new RuntimeException("panel sync: $unresolved unconfirmed");
    }
}
