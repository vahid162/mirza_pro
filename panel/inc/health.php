<?php
require_once __DIR__.'/../../db/invoice_health.php';
require_once __DIR__.'/../../db/transport_health.php';
require_once __DIR__.'/../../cronbot/jobs.php';

function healthAge($ts,int $now): string
{
    if (!is_numeric($ts) || $ts<1 || $ts>$now+60) return 'نامشخص';
    $age=max(0,$now-(int)$ts);
    return match(true) {
        $age<60 => $age.' ثانیه پیش',
        $age<3600 => intdiv($age,60).' دقیقه پیش',
        $age<86400 => intdiv($age,3600).' ساعت پیش',
        default => intdiv($age,86400).' روز پیش',
    };
}

function healthDatabase(PDO $pdo, string $test): array
{
    $counts = $pdo->query("SELECT
        (SELECT COUNT(*) FROM payment_report WHERE payment_Status='waiting') AS receipts,
        (SELECT COUNT(*) FROM payment_report WHERE payment_Status IN ('processing','fulfilling','review')) AS payments,
        (SELECT COUNT(*) FROM invoice WHERE Status IN ('processing','review')) AS sales,
        (SELECT COUNT(*) FROM service_other WHERE status IN ('processing','review')) AS services,
        (SELECT COUNT(*) FROM service_other WHERE (type='location_transfer' AND (status='pending' OR output='destination_review'))
           OR (type='change_location' AND output='source_cleanup_pending')) AS transfers,
        (SELECT COUNT(*) FROM invoice WHERE notifctions LIKE '%\"state\":\"held\"%') AS held,
        (SELECT COUNT(*) FROM user WHERE checkstatus IN ('1','2')) AS pending_users")->fetch(PDO::FETCH_ASSOC);
    return array_map('intval',$counts)+invoiceHealth($pdo,$test);
}

// Keep only numeric aggregates and trusted local labels in the view model.
function healthDashboard(array $db, string $dir, int $now): array
{
    $read = static fn($file)=>TransportHealth::read($dir.'/'.$file.'.json');
    $cron=$read('cron_status');
    $tg=$read('transport_health');
    $hook=$read('webhook_health');
    $scan=$read('notification_health');
    $backup=$read('verified_backup');
    $queue=$read('.broadcast/state');
    $alerts=[];
    $dispatch=(int)($cron['dispatcher'] ?? 0);
    $lastHook=(int)($hook['updated_at'] ?? 0);
    $lastScan=(int)($scan['updated_at'] ?? 0);
    $verified=(int)($backup['verified_at'] ?? 0);
    $hookOk=!empty($hook['ok']) && !empty($hook['matches']) && $lastHook>=$now-1200;
    $pending=$hook['pending'] ?? null;
    $cronOk=$dispatch>=$now-150 && $dispatch<=$now+30 && !empty($cron['pdo_mysql']);
    if (!$cronOk) $alerts[]='آخرین اجرای سالم کران در ۱۵۰ ثانیهٔ اخیر تأیید نشد.';
    if (!$hookOk) $alerts[]='بررسی وب‌هوک کامل نیست یا مسیر آن تغییر کرده است.';
    if ($pending>0) $alerts[]='تلگرام هنوز تعدادی پیام در انتظار تحویل دارد.';
    if (($hook['last_error'] ?? 0)>$now-86400) $alerts[]='تلگرام در ۲۴ ساعت اخیر خطای وب‌هوک گزارش کرده است.';
    if (!$verified || $verified<$now-7*86400) $alerts[]='در هفت روز اخیر بازیابی موفق بکاپ در این پنل ثبت نشده است.';
    if (!$db) $alerts[]='آمار دیتابیس در دسترس نیست.';
    if (($db['payments'] ?? 0)+($db['sales'] ?? 0)+($db['services'] ?? 0)>0)
        $alerts[]='عملیات مالی باز است. پیش از هر اقدام، وضعیت درگاه و سرویس را تطبیق دهید.';
    if (($db['transfers'] ?? 0)+($db['action_review'] ?? 0)>0) $alerts[]='نتیجهٔ بعضی تغییرات پنل نیاز به بررسی دارد.';
    $jobs=[];
    $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Asia/Tehran'));
    foreach (mirza_cron_jobs() as $item) {
        $row=$cron['jobs'][$item['job']] ?? [];
        $failures=0;
        for ($i=0;$i<7;++$i) $failures+=(int)($row['daily'][$today->modify("-$i days")->format('Y-m-d')]['failure'] ?? 0);
        $ok=empty($row['error']);
        if (!$ok) $alerts[]='خطا در اجرای «'.$item['title'].'»';
        $jobs[]=['title'=>$item['title'],'status'=>empty($row['time'])?'بدون نمونه':($ok?'موفق':'خطا'),
            'duration'=>isset($row['duration_ms'])?round((float)$row['duration_ms']).' ms':'—',
            'last'=>healthAge($row['last_success_at'] ?? ($ok?($row['time'] ?? null):null),$now),
            'failures'=>$failures];
    }
    $panels=[];
    foreach (($scan['panels'] ?? []) as $panel) {
        $ok=($panel['ok'] ?? false)===true;
        if (!$ok) $alerts[]='خواندن پنل شمارهٔ '.(int)$panel['id'].' موفق نبود.';
        $panels[]=[(int)$panel['id'],$ok?'پاسخ معتبر':'ناموفق',(int)($panel['duration_ms'] ?? 0),(int)($panel['scanned'] ?? 0)];
    }
    if ($lastScan<$now-1200) $alerts[]='بیش از ۲۰ دقیقه از آخرین بررسی پنل‌ها گذشته یا هنوز نمونه‌ای ثبت نشده است.';
    $broadcast=0;
    foreach (($queue['jobs'] ?? []) as $job) $broadcast+=max(0,(int)($job['remaining'] ?? 0));
    $held=count(glob($dir.'/.broadcast/*-review-*.json') ?: [])+($db['held'] ?? 0);
    if ($held) $alerts[]='تحویل پیام نامشخص است. پیش از ارسال مجدد سوابق را بررسی کنید.';
    $day=TransportHealth::totals($tg,$now,24);
    $week=TransportHealth::totals($tg,$now,168);
    if ($day['fatal']) $alerts[]='در پردازش پیام‌های ورودی خطای جدی ثبت شده است.';
    $cards=[
        ['آخرین اجرای کران',healthAge($dispatch,$now),$cronOk?'زمان‌بند پاسخ می‌دهد':'بررسی لازم است'],
        ['وب‌هوک تلگرام',$hookOk?'مسیر تأیید شد':'تأیید نشده',healthAge($lastHook,$now)],
        ['صف پیام تلگرام',!empty($hook['ok']) && is_numeric($pending)?(int)$pending:'—','در انتظار دریافت'],
        ['بازیابی بکاپ',healthAge($verified,$now),'آخرین آزمون موفق'],
    ];
    $items=['رسید در انتظار تأیید'=>'receipts','پرداخت باز یا نیازمند بررسی'=>'payments','خرید باز'=>'sales',
        'خدمت جانبی باز'=>'services','انتقال نیازمند بررسی'=>'transfers','درخواست تغییر وضعیت کاربر'=>'pending_users',
        'فاکتور مرتبط با پنل غایب'=>'without_panel','حذف‌شده از صف بررسی به دلیل نبود پنل'=>'skipped_missing',
        'فاکتور غیرآزمایشی روی پنل فعال'=>'with_active_panel','تلاش مجدد پایش'=>'retrying'];
    $summary=['باقی‌ماندهٔ ارسال همگانی'=>$broadcast,'پیام با تحویل نامشخص'=>$held];
    foreach($items as $name=>$key) $summary[$name]=$db[$key] ?? '—';
    $metrics=['accepted'=>'ورودی احرازشده','duplicate'=>'پیام تکراری','busy'=>'تداخل پردازش کاربر','fatal'=>'خطای جدی',
        'api_ok'=>'پاسخ موفق تلگرام','rate_limit'=>'محدودیت ۴۲۹','transport'=>'وقفهٔ ارتباط','rejected'=>'پاسخ ناموفق دیگر'];
    $scanAgo=healthAge($lastScan,$now);
    $hookError=$hookOk && empty($hook['last_error'])?'ثبت نشده':healthAge($hook['last_error'] ?? null,$now);
    $statsSince=healthAge($tg['updated_at'] ?? null,$now);
    return compact('cards','jobs','panels','summary','metrics','day','week','alerts','scanAgo','hookError','statsSince');
}
