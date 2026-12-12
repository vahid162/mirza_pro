<?php
require_once __DIR__.'/../db/transport_health.php';
$tmp = sys_get_temp_dir().'/mirza-metric-'.bin2hex(random_bytes(6));
$now = 2000000000;
try {
    TransportHealth::add('accepted',0,$tmp,$now-168*3600);
    TransportHealth::add('accepted',0,$tmp,$now-24*3600);
    TransportHealth::add('accepted',0,$tmp,$now-23*3600);
    TransportHealth::add('rate_limit',42,$tmp,$now);
    TransportHealth::add('rate_limit',1,$tmp,$now+1);
    TransportHealth::add('unknown-token',0,$tmp,$now+1);
    $a=TransportHealth::read($tmp);
    if ($a['until']!==$now+42 || count($a['hours'])!==3 || str_contains(file_get_contents($tmp),'unknown-token')
        || TransportHealth::totals($a,$now,24)['accepted']!==1 || TransportHealth::totals($a,$now,168)['accepted']!==2
        || TransportHealth::totals($a,$now,24)['rate_limit']!==2) throw new RuntimeException('metrics');
    echo "Transport counters and cooldown passed\n";
} finally {
    foreach ([$tmp,$tmp.'.lock',$tmp.'.tmp'] as $f) if (is_file($f)) unlink($f);
}
