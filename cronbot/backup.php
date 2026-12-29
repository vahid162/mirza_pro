<?php

// No application bootstrap here. Exporting a database never contacts Telegram.
final class BackupFailure extends RuntimeException {}

function backupWriteAll($stream, string $data): void
{
    while ($data !== '') {
        $written = @fwrite($stream, $data);
        if (!$written) throw new BackupFailure('Incomplete backup write', 10);
        $data = substr($data, $written);
    }
}

function backupIdentifier(string $name): string
{
    return chr(96) . str_replace(chr(96), chr(96) . chr(96), $name) . chr(96);
}

/** New file only. Never commit or roll back work owned by another cron job. */
function backupDumpDatabaseWithPdo(PDO $pdo, string $targetFile): array
{
    if ($pdo->inTransaction()) throw new BackupFailure('Transaction already active', 11);
    $mode = umask(0077);
    try {
        $stream = @fopen($targetFile, 'xb');
    } finally {
        umask($mode);
    }
    if (!$stream) throw new BackupFailure('Cannot create backup', 12);

    $bytes = $rows = 0;
    $hash = hash_init('sha256');
    $write = static function (string $sql) use ($stream, $hash, &$bytes) {
        $bytes += strlen($sql);
        if ($bytes > 50_000_000) throw new BackupFailure('Document too large', 13);
        backupWriteAll($stream, $sql);
        hash_update($hash, $sql);
    };
    $complete = false;
    try {
        if ($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false || !$pdo->beginTransaction()) {
            throw new BackupFailure('Snapshot failed', 14);
        }
        $buffered = null;
        try {
            // Bound memory use without changing later jobs sharing the same connection.
            if (class_exists(Pdo\Mysql::class) && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $buffered = $pdo->getAttribute(Pdo\Mysql::ATTR_USE_BUFFERED_QUERY);
                $pdo->setAttribute(Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
            }
            $tables = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.tables
                WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_NUM);
            if (!$tables) throw new BackupFailure('No backup tables', 15);
            $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
            foreach ($tables as [$table, $engine]) {
                // Refuse to claim a consistent backup for nontransactional tables or views.
                if ($engine !== 'InnoDB') throw new BackupFailure('Unsupported backup table', 16);
                $name = backupIdentifier($table);
                $create = $pdo->query('SHOW CREATE TABLE ' . $name)->fetchColumn(1);
                if (!$create) throw new BackupFailure('Table definition missing', 17);
                $write("DROP TABLE IF EXISTS $name;\n$create;\n\n");
                $count = (int) $pdo->query('SELECT COUNT(*) FROM ' . $name)->fetchColumn();
                // One cursor per table avoids missing/duplicating rows between unordered OFFSET pages.
                $cursor = $pdo->query('SELECT * FROM ' . $name);
                $read = 0;
                $batch = [];
                $batchBytes = 0;
                try {
                    while (($row = $cursor->fetch(PDO::FETCH_ASSOC)) !== false) {
                        if ($read++ === 0) {
                            $columns = implode(',', array_map('backupIdentifier', array_keys($row)));
                            $prefix = "INSERT INTO $name ($columns) VALUES\n";
                        }
                        $cells = [];
                        foreach ($row as $value) {
                            $cell = $value === null ? 'NULL' : $pdo->quote((string) $value);
                            if ($cell === false) throw new BackupFailure('Cannot quote backup value', 18);
                            $cells[] = $cell;
                        }
                        $line = '(' . implode(',', $cells) . ')';
                        $batch[] = $line;
                        $batchBytes += strlen($line);
                        if ($batchBytes >= 512 * 1024 || count($batch) >= 500) {
                            $write($prefix . implode(",\n", $batch) . ";\n");
                            $batch = [];
                            $batchBytes = 0;
                        }
                    }
                    if ($batch) $write($prefix . implode(",\n", $batch) . ";\n");
                } finally {
                    $cursor->closeCursor();
                }
                if ($count !== $read) throw new BackupFailure('Row count mismatch', 19);
                $rows += $read;
            }
            $write("SET FOREIGN_KEY_CHECKS=1;\n");
        } finally {
            try {
                if ($pdo->inTransaction()) $pdo->rollBack();
            } finally {
                if ($buffered !== null) $pdo->setAttribute(Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, $buffered);
            }
        }
        if (!@fflush($stream) || (function_exists('fsync') && !@fsync($stream)) || !@fclose($stream)) {
            throw new BackupFailure('Cannot finalize backup', 20);
        }
        clearstatcache(true, $targetFile);
        $sha256 = hash_final($hash);
        if (@filesize($targetFile) !== $bytes || @hash_file('sha256', $targetFile) !== $sha256) {
            throw new BackupFailure('Backup verification failed', 21);
        }
        $complete = true;
        return ['tables' => count($tables), 'rows' => $rows, 'bytes' => $bytes, 'sha256' => $sha256];
    } finally {
        if (is_resource($stream)) @fclose($stream);
        if (!$complete) @unlink($targetFile);
    }
}

function backupPrivateDirectory(): string
{
    $root = dirname(__DIR__);
    $tmp = realpath(sys_get_temp_dir());
    $doc = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
    if (!$tmp || str_starts_with($tmp . '/', $root . '/') || ($doc && str_starts_with($tmp . '/', $doc . '/'))) {
        throw new BackupFailure('Invalid private backup location', 22);
    }
    $dir = $tmp . '/mirza-backup-' . substr(hash('sha256', $root), 0, 20);
    if (!is_dir($dir) && !@mkdir($dir, 0700)) throw new BackupFailure('Cannot create private directory', 23);
    if (is_link($dir) || realpath($dir) !== $dir || (fileperms($dir) & 0777) !== 0700
        || !function_exists('posix_geteuid') || fileowner($dir) !== posix_geteuid()) {
        throw new BackupFailure('Untrusted backup directory', 24);
    }
    return $dir;
}

/** Never resend an ambiguous request. An API error or missing document is not a receipt. */
function backupSendDocument(string $file, string $filename, array $fields, callable $send): void
{
    clearstatcache(true, $file);
    $size = @filesize($file);
    if (!$size || $size > 50_000_000) throw new BackupFailure('Invalid document size', 25);
    $fields['document'] = new CURLFile($file, 'application/octet-stream', $filename);
    $response = $send('sendDocument', $fields, null, false);
    $doc = $response['result']['document'] ?? [];
    if (($response['ok'] ?? null) !== true || !is_string($doc['file_id'] ?? null) || $doc['file_id'] === ''
        || (array_key_exists('file_size', $doc) && $doc['file_size'] !== $size)) {
        throw new BackupFailure('No verified document receipt', 26);
    }
}

function backupSaveState(string $file, array $state): void
{
    $json = json_encode($state, JSON_THROW_ON_ERROR);
    $mode = umask(0077);
    try {
        if (@file_put_contents($file . '.part', $json) !== strlen($json) || !@rename($file . '.part', $file)) {
            throw new BackupFailure('Cannot persist backup status', 27);
        }
    } finally {
        umask($mode);
    }
}

/** Called under the instance lock in run.php. Keep one verified snapshot on failure. */
function backupSendDatabase(PDO $pdo, string $dir, array $fields, callable $send): bool
{
    $slot = intdiv(time(), 60);
    $attempt = $dir . '/attempt.json';
    $receipt = $dir . '/last-sent.json';
    if (is_file($attempt) && (json_decode(file_get_contents($attempt), true)['slot'] ?? null) === $slot) {
        if (is_file($receipt) && (json_decode(file_get_contents($receipt), true)['slot'] ?? null) === $slot) return false;
        throw new BackupFailure('Previous delivery unconfirmed', 28);
    }
    $pending = $dir . '/pending.sql';
    $file = $dir . '/export.part';
    if (is_file($file) && !@unlink($file)) throw new BackupFailure('Cannot clear interrupted export', 29);
    $stats = backupDumpDatabaseWithPdo($pdo, $file);
    if (!@rename($file, $pending)) throw new BackupFailure('Cannot stage verified backup', 30);
    backupSaveState($attempt, ['slot' => $slot]);
    backupSendDocument($pending, 'backup_' . date('Y-m-d') . '.sql', $fields, $send);
    backupSaveState($receipt, ['slot' => $slot, 'sent_at' => time()] + $stats);
    if (!@unlink($pending)) throw new BackupFailure('Cannot remove delivered backup', 31);
    return true;
}
