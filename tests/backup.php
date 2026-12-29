<?php
// No bot config, live database or network. A fake PDO models the dump cursor.
require_once dirname(__DIR__) . '/cronbot/backup.php';
error_reporting(E_ALL);
set_error_handler(static function ($n, $message, $file, $line) {
    if ($n & error_reporting()) throw new ErrorException($message, 0, $n, $file, $line);
    return false;
});

final class BackupRows extends PDOStatement
{
    public function __construct(private array $values) {}
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->values; }
    public function fetchColumn(int $column = 0): mixed { return $this->values[0][$column]; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return array_shift($this->values) ?? false;
    }
    public function closeCursor(): bool { return true; }
}

final class BackupFixture extends PDO
{
    public bool $active = false;
    public bool $repeatable = false;
    public bool $buffered = true;
    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : $this->buffered;
    }
    public function setAttribute(int $attribute, mixed $value): bool
    {
        $this->buffered = $value;
        return true;
    }
    public int $rollbacks = 0;
    public function __construct(public string $failure = '') {}
    public function exec(string $statement): int|false
    {
        $this->repeatable = $statement === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
        return 0;
    }
    public function beginTransaction(): bool { return $this->active = $this->repeatable; }
    public function inTransaction(): bool { return $this->active; }
    public function rollBack(): bool { ++$this->rollbacks; $this->active = false; return true; }
    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return $this->failure === 'quote' ? false : "'" . addslashes($string) . "'";
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (!$this->active) throw new LogicException('Read outside snapshot');
        if (str_contains($query, 'information_schema.tables')) {
            if ($this->failure === 'empty') return new BackupRows([]);
            return new BackupRows([['test', $this->failure === 'engine' ? 'MyISAM' : 'InnoDB'], ['blank', 'InnoDB']]);
        }
        $empty = str_contains($query, 'blank');
        if (str_starts_with($query, 'SHOW CREATE TABLE')) {
            return new BackupRows([[null, 'CREATE TABLE ' . ($empty ? 'blank' : 'test') . '(name text, note text)']]);
        }
        if (str_starts_with($query, 'SELECT COUNT(*)')) {
            return new BackupRows([[$empty ? 0 : ($this->failure === 'truncated' ? 502 : 501)]]);
        }
        if (!str_starts_with($query, 'SELECT *') || str_contains($query, 'OFFSET')) throw new LogicException('Unexpected scan');
        return new BackupRows($empty ? [] : array_fill(0, 501, ['name' => "سلام'o", 'note' => null]));
    }
}

$checks = 0;
function backupCheck($ok, string $test): void
{
    ++$GLOBALS['checks'];
    if (!$ok) throw new LogicException($test);
}
function mustFailBackup(callable $run, int $code): void
{
    try { $run(); } catch (BackupFailure $e) {
        backupCheck($e->getCode() === $code, 'Unexpected failure code ' . $e->getCode());
        return;
    }
    throw new LogicException('Unexpected success');
}

$fixture = sys_get_temp_dir() . '/mirza-backup-test-' . bin2hex(random_bytes(10));
mkdir($fixture, 0700);
try {
    $file = $fixture . '/copy.sql';
    $db = new BackupFixture();
    $info = backupDumpDatabaseWithPdo($db, $file);
    $dump = file_get_contents($file);
    backupCheck($db->repeatable && !$db->active && $db->rollbacks === 1 && $db->buffered, 'Restore transaction and buffering');
    backupCheck($info === ['tables' => 2, 'rows' => 501, 'bytes' => strlen($dump), 'sha256' => hash('sha256', $dump)], 'Dump metadata');
    backupCheck((fileperms($file) & 0777) === 0600, 'SQL permissions');
    backupCheck(str_ends_with($dump, "SET FOREIGN_KEY_CHECKS=1;\n") && substr_count($dump, 'INSERT INTO') === 2, 'Chunk boundary');
    backupCheck(substr_count($dump, "سلام\\'o',NULL") === 501 && str_contains($dump, 'CREATE TABLE blank'), 'Values and empty table');
    mustFailBackup(fn() => backupDumpDatabaseWithPdo($db, $file), 12);
    backupCheck(hash_file('sha256', $file) === $info['sha256'], 'Existing file unchanged');
    unlink($file);
    $db->active = true;
    mustFailBackup(fn() => backupDumpDatabaseWithPdo($db, $file), 11);
    backupCheck($db->active && $db->rollbacks === 1 && !file_exists($file), 'Outer transaction untouched');
    foreach (['engine'=>16, 'empty'=>15, 'quote'=>18, 'truncated'=>19] as $failure=>$code) {
        $db = new BackupFixture($failure);
        mustFailBackup(fn() => backupDumpDatabaseWithPdo($db, $file), $code);
        backupCheck(!$db->active && $db->rollbacks === 1 && $db->buffered && !is_file($file), 'No incomplete backup');
    }
    $readonly = fopen(__FILE__, 'rb');
    mustFailBackup(fn() => backupWriteAll($readonly, 'x'), 10);
    fclose($readonly);

    $db = new BackupFixture();
    $pending = $fixture . '/pending.sql';
    $calls = 0;
    $send = static function ($method, $data, $token, $retry) use (&$calls, &$response, $db, $pending) {
        ++$calls;
        backupCheck($method === 'sendDocument' && !$db->active && $token === null && $retry === false, 'No retries or network during transaction');
        backupCheck($data['document']->getFilename() === $pending && is_file($pending), 'Only verified file sent');
        return $response;
    };
    foreach ([
        false, ['ok'=>false], ['ok'=>true], ['ok'=>true,'result'=>['document'=>['file_id'=>'x','file_size'=>null]]], ['ok'=>true, 'result'=>['document'=>['file_id'=>'x','file_size'=>2]]],
    ] as $i => $response) {
        mustFailBackup(fn() => backupSendDatabase($db, $fixture, [], $send), 26);
        backupCheck($calls === $i+1 && is_file($pending) && !is_file($fixture . '/last-sent.json'), 'Retain unacknowledged backup');
        mustFailBackup(fn() => backupSendDatabase($db, $fixture, [], $send), 28);
        backupCheck($calls === $i+1, 'No same-slot retry');
        unlink($fixture . '/attempt.json'); // simulate next scheduled run
    }
    $response = ['ok'=>true, 'result'=>['document'=>['file_id'=>'x','file_size'=>$info['bytes']]]];
    backupCheck(backupSendDatabase($db, $fixture, [], $send), 'Acknowledged send');
    $receipt = json_decode(file_get_contents($fixture . '/last-sent.json'), true);
    backupCheck(!is_file($pending) && $receipt['sha256'] === $info['sha256'] && $receipt['rows'] === 501, 'Acknowledgment and cleanup');
    backupCheck(!backupSendDatabase($db, $fixture, [], $send) && $calls === 6, 'No duplicate after success');
    backupCheck((fileperms($fixture . '/last-sent.json') & 0777) === 0600, 'Private receipt');
    echo "Internal backup: PASS ($checks checks)\n";
} finally {
    foreach (glob($fixture . '/*') as $path) unlink($path);
    rmdir($fixture);
}
