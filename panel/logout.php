<?php
require_once __DIR__ . '/inc/config.php';
require_auth();
csrf_check_post();
panel_session_logout();
header('Location: login.php');
exit;
