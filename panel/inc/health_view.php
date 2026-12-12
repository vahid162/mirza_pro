<?php
if (!isset($model)) exit;
$display=static fn($s)=>htmlspecialchars(strtr((string)$s,array_combine(range(0,9),mb_str_split('۰۱۲۳۴۵۶۷۸۹'))),ENT_QUOTES,'UTF-8');
?>
<section dir="rtl" lang="fa" class="bot-health">
  <header><h1>سلامت ربات</h1><a href="health.php" class="btn-glass">تازه‌سازی</a></header>
  <div class="health-cards">
    <?php foreach ($model['cards'] as [$label,$value,$hint]): ?>
      <article><span><?= $display($label) ?></span><strong><?= $display($value) ?></strong><small><?= $display($hint) ?></small></article>
    <?php endforeach; ?>
  </div>
  <?php if ($model['alerts']): ?>
  <aside role="status"><h2>نیاز به بررسی</h2><ul>
    <?php foreach($model['alerts'] as $alert): ?><li><?= $display($alert) ?></li><?php endforeach; ?>
  </ul></aside>
  <?php endif; ?>
  <div class="health-pair">
    <article><h2>پیام‌ها و درخواست‌ها</h2>
      <p>آخرین نمونه <?= $display($model['statsSince']) ?> · خطای اخیر وب‌هوک <?= $display($model['hookError']) ?></p>
      <table><thead><tr><th>رویداد</th><th>۲۴ ساعت</th><th>۷ روز</th></tr></thead><tbody>
      <?php foreach ($model['metrics'] as $key=>$name): ?>
        <tr><th><?= $display($name) ?></th><td><?= $display($model['day'][$key]) ?></td><td><?= $display($model['week'][$key]) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <p>شمارنده‌ها از زمان فعال‌سازی، به تفکیک ساعت ثبت می‌شوند. ساعت جاری هنوز کامل نشده است.</p>
    </article>
    <article><h2>صف‌ها و سفارش‌ها</h2><p>تعداد ردیف‌های فعلی در هر گروه</p>
      <dl><?php foreach ($model['summary'] as $name=>$value): ?>
        <div><dt><?= $display($name) ?></dt><dd><?= $display($value) ?></dd></div>
      <?php endforeach; ?></dl>
    </article>
  </div>
  <article><h2>پاسخ پنل‌های مرزبان</h2><p>آخرین بررسی <?= $display($model['scanAgo']) ?></p>
    <?php if (!$model['panels']): ?><p>هنوز گزارشی در دسترس نیست.</p><?php else: ?>
      <table><thead><tr><th>پنل</th><th>پاسخ</th><th>زمان اجرا</th><th>بررسی شده</th></tr></thead><tbody>
      <?php foreach($model['panels'] as [$id,$status,$ms,$count]): ?>
        <tr><th><?= $display($id) ?></th><td><?= $display($status) ?></td><td dir="ltr"><?= $display($ms) ?> ms</td><td><?= $display($count) ?></td></tr>
      <?php endforeach; ?></tbody></table>
    <?php endif; ?>
  </article>
  <article><h2>اجرای کران</h2><p>زمان آخرین اجرای موفق و تعداد خطاهای امروز و شش روز گذشته به وقت تهران</p>
    <div class="health-scroll" tabindex="0" role="region" aria-label="جزئیات اجرای وظایف">
      <table><thead><tr><th>وظیفه</th><th>نتیجه</th><th>آخرین موفقیت</th><th>مدت اجرا</th><th>خطا</th></tr></thead>
      <tbody><?php foreach ($model['jobs'] as $job): ?>
        <tr><th><?= $display($job['title']) ?></th><td><?= $display($job['status']) ?></td>
        <td><?= $display($job['last']) ?></td><td dir="ltr"><?= $display($job['duration']) ?></td><td><?= $display($job['failures']) ?></td></tr>
      <?php endforeach; ?></tbody></table>
    </div>
  </article>
</section>
