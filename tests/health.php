<?php
if (PHP_SAPI!=='cli') exit;
$root=dirname(__DIR__);
require_once $root.'/panel/inc/health.php';
$dir=sys_get_temp_dir().'/test-status-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
mkdir($dir.'/.broadcast',0700);
$t=time();
$entry=file_get_contents($root.'/panel/health.php');
if (strpos($entry,'require_auth();')===false || strpos($entry,'require_auth();')>strpos($entry,'healthDatabase(')) throw new RuntimeException('Authentication ordering');
try {
    $missing=healthDashboard([],$dir,$t);
    if (!$missing['alerts'] || $missing['cards'][2][1]!=='—') throw new RuntimeException('Missing metrics');
    $sample=['sensitive'=>'PRIVATE_SAMPLE'];
    $store = static fn($name,$data)=>file_put_contents($dir.'/'.$name.'.json',json_encode($data+$sample));
    $jobs=[];
    foreach (mirza_cron_jobs() as $item) $jobs[$item['job']]=['time'=>$t-45,'last_success_at'=>$t-41,'duration_ms'=>84];
    $store('cron_status',['dispatcher'=>$t-42,'pdo_mysql'=>true,'jobs'=>$jobs]);
    $store('webhook_health',['ok'=>true,'matches'=>true,'pending'=>0,'updated_at'=>$t-150]);
    $store('notification_health',['panels'=>[['id'=>1,'ok'=>true,'duration_ms'=>315,'scanned'=>39]],'updated_at'=>$t-160]);
    $store('verified_backup',['verified_at'=>$t-4100]);
    $store('.broadcast/state',['jobs'=>[['remaining'=>5,'message'=>'PRIVATE_SAMPLE']]]);
    $store('transport_health',['updated_at'=>$t-53,'hours'=>[intdiv($t,3600)=>['accepted'=>12,'api_ok'=>17],intdiv($t,3600)-25=>['accepted'=>3]]]);
    $model=healthDashboard(['receipts'=>1,'services'=>0,'payments'=>0,'sales'=>0,'pending_users'=>0,'retrying'=>0,'transfers'=>0,'without_panel'=>34,'skipped_missing'=>25,'with_active_panel'=>220],$dir,$t);
    if ($model['alerts'] || $model['week']['accepted']!==15 || $model['day']['accepted']!==12
        || count($model['jobs'])!==count($jobs) || str_contains(json_encode($model),'PRIVATE_SAMPLE')) throw new RuntimeException('Dashboard data');
    $late=healthDashboard(['payments'=>1],$dir,$t+7200);
    if (count($late['alerts'])<4) throw new RuntimeException('Stale data shown as healthy');
    ob_start();
    include $root.'/panel/inc/health_view.php';
    $html=ob_get_clean();
    if (str_contains($html,'PRIVATE_SAMPLE') || !str_contains($html,'سلامت ربات')) throw new RuntimeException('View safety');
} finally {
    foreach (array_merge(glob($dir.'/*.json'),glob($dir.'/.broadcast/*.json')) as $file) unlink($file);
    rmdir($dir.'/.broadcast');
    rmdir($dir);
}
echo "Health dashboard: PASS\n";
