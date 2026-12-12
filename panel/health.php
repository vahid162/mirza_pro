<?php
require_once __DIR__.'/inc/config.php';
require_auth();
header('Cache-Control: private, no-store');
require_once __DIR__.'/inc/health.php';
try {
    $db=healthDatabase($pdo,$textbotlang['common']['labels']['testServiceName']);
} catch (Throwable $e) {
    $db=[];
}
$model=healthDashboard($db,dirname(__DIR__).'/storage',time());
$pageTitle='سلامت ربات';
$activeNav='health';
$showPageHead=false;
include __DIR__.'/inc/layout_head.php';
include __DIR__.'/inc/health_view.php';
include __DIR__.'/inc/layout_foot.php';
