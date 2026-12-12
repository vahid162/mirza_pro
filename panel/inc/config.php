<?php

require_once __DIR__ . '/auth.php';
panel_session_configure();
header('Referrer-Policy: same-origin');
header('X-Frame-Options: SAMEORIGIN');

require __DIR__ . '/../../config.php';
require __DIR__ . '/../../function.php';

date_default_timezone_set('Asia/Tehran');

$panelLanguages = ['fa' => 'فارسی', 'en' => 'English', 'ru' => 'Русский', 'zh' => '中文'];
$panelLang = $_GET['lang'] ?? $_COOKIE['panel_lang'] ?? 'fa';
if (!is_string($panelLang) || !isset($panelLanguages[$panelLang])) {
    $panelLang = 'fa';
}
if (isset($_GET['lang'])) {
    setcookie('panel_lang', $panelLang, ['expires' => time() + 31536000] + panel_cookie_options());
}
$textbotlang = languagechange(null, $panelLang);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
