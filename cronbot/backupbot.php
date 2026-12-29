<?php
if (PHP_SAPI !== 'cli') return;
chdir(__DIR__);
require_once '../config.php';
require_once '../function.php';
require_once '../botapi.php';
require_once __DIR__ . '/backup.php';

function backupCollectFiles(string $source, string $localName, array &$map): void
{
    if (is_link($source)) throw new BackupFailure('Archive source is a link', 32);
    if (is_file($source)) {
        $map[$localName] = $source;
        return;
    }
    $entries = is_dir($source) ? @scandir($source) : false;
    if (!$entries) throw new BackupFailure('Cannot read archive source', 33);
    foreach ($entries as $item) {
        if ($item !== '.' && $item !== '..') backupCollectFiles("$source/$item", "$localName/$item", $map);
    }
}

function backupCreateArchive(array $sources, string $archiveBasePath): ?string
{
    $map = [];
    foreach ($sources as $source) {
        if (file_exists($source)) backupCollectFiles($source, basename($source), $map);
    }
    if (!$map) return null;

    if (class_exists('ZipArchive')) {
        $path = $archiveBasePath . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new BackupFailure('Cannot open archive', 34);
        }
        foreach ($map as $name => $source) {
            if (!$zip->addFile($source, $name)) throw new BackupFailure('Incomplete archive', 35);
        }
        if (!$zip->close() || $zip->open($path, ZipArchive::CHECKCONS) !== true || $zip->numFiles !== count($map)) {
            throw new BackupFailure('Archive verification failed', 36);
        }
        $zip->close();
        return $path;
    }
    if (!class_exists('PharData')) throw new BackupFailure('No archive provider', 37);
    $path = $archiveBasePath . '.tar';
    $tar = new PharData($path);
    $tar->buildFromIterator(new ArrayIterator($map));
    $tar->compress(Phar::GZ);
    unset($tar);
    if (!unlink($path)) throw new BackupFailure('Cannot clear archive', 38);
    return $path . '.gz';
}

$setting = config_all('setting');
if (isTelegramChatIdEmpty($setting['Channel_Report'] ?? '')) return;
$textbotlang = languagechange();
$backupTarget = [
    'chat_id' => $setting['Channel_Report'],
    'message_thread_id' => config_get('topic', 'backupfile'),
];
try {
    $backupDir = backupPrivateDirectory();
    $sent = backupSendDatabase($pdo, $backupDir, $backupTarget + [
        'caption' => $textbotlang['Admin']['report']['backupCaption'],
    ], 'telegram');
    if (!$sent) return;

    // A failed reseller archive must never prevent the main database backup.
    foreach (select('botsaz', '*', null, null, 'fetchAll') ?: [] as $bot) {
        $botFolder = dirname(__DIR__) . '/vpnbot/' . $bot['id_user'] . $bot['username'];
        if (!is_dir($botFolder)) continue;
        if (!preg_match('/^[0-9]+[a-zA-Z0-9_]+$/D', $bot['id_user'] . $bot['username'])
            || realpath($botFolder) !== $botFolder) throw new BackupFailure('Invalid archive directory', 39);
        $base = $backupDir . '/file';
        foreach (['.zip', '.tar', '.tar.gz'] as $suffix) {
            if (is_file($base . $suffix) && !@unlink($base . $suffix)) throw new BackupFailure('Stale archive', 40);
        }
        $archive = backupCreateArchive([
            $botFolder . '/data',
            $botFolder . '/product.json',
            $botFolder . '/product_name.json',
        ], $base);
        if ($archive === null) continue;
        backupSendDocument($archive, basename($archive), $backupTarget + [
            'caption' => "@{$bot['username']} | {$bot['id_user']}",
        ], 'telegram');
        if (!unlink($archive)) throw new BackupFailure('Cannot clear sent archive', 41);
    }
} catch (Throwable $failure) {
    // Preserve the existing generic alert, but also fail the dispatcher job.
    try {
        telegram('sendmessage', $backupTarget + ['text' => $textbotlang['keyboard']['backupError']], null, false);
    } finally {
        throw $failure;
    }
}
