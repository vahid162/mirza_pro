<?php
// Add the referral ledger once on a paused 0.9.8 installation. No historical payouts.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$definition = require __DIR__ . '/tables/referral_commissions.php';
$ddl = "CREATE TABLE referral_commissions (\n" . $definition['create'] . "\n) " . $definition['options'] . ";\n";
if ($argc === 2 && $argv[1] === '--print-sql') {
    echo $ddl;
    exit;
}
if ($argc !== 2 || $argv[1] !== '--apply') {
    fwrite(STDERR, "Run with --print-sql or --apply on a backed-up, paused installation.\n");
    exit(2);
}
try {
    require dirname(__DIR__) . '/config.php';
    $schema = $pdo->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name IN ('invoice','payment_report','user','affiliates','config')
        AND ENGINE='InnoDB'")->fetchColumn();
    if ((int) $schema !== 5) throw new RuntimeException();
    if ($pdo->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name='referral_commissions'")->fetchColumn()) {
        fwrite(STDERR, "Referral ledger already exists. Verify its definition before continuing. No changes made.\n");
        exit(3);
    }
    $pdo->exec($ddl);
    echo "Created empty referral_commissions ledger.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Ledger migration failed. Verify the configured database and permissions.\n");
    exit(1);
}
