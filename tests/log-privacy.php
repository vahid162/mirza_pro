<?php
require dirname(__DIR__) . '/cronbot/log_retention.php';
$root = sys_get_temp_dir() . '/mirza-log-' . bin2hex(random_bytes(6));
mkdir($root . '/storage',0700,true);
try {
    for ($i = 0; $i < 6; $i++) {
        file_put_contents($root . '/error_log', "test-$i");
        mirzaRotateLogs($root, 5);
    }
    if (count(glob($root . '/storage/*.log')) !== 4
        || file_get_contents($root . '/storage/archive-web-1.log') !== 'test-5'
        || file_get_contents($root . '/storage/archive-web-4.log') !== 'test-2') {
        throw new RuntimeException('Unexpected log rotation');
    }
    $src = file_get_contents(dirname(__DIR__) . '/function.php');
    if (!preg_match('/\$logss = ([^;]+);/', $src, $m) || preg_match('/value|where|step|user/i',$m[1])) {
        throw new RuntimeException('Sensitive fields in change log');
    }
    echo "Log privacy and rotation passed\n";
} finally {
    foreach (glob($root . '/storage/*.log') as $file) unlink($file);
    if (is_file($root . '/error_log')) unlink($root . '/error_log');
    rmdir($root . '/storage');
    rmdir($root);
}
