<?php
chdir(__DIR__);
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../db/broadcast.php';

$broadcast = new BroadcastSpool(dirname(__DIR__));
if (TransportHealth::backgroundDelay() === 0) $broadcast->dispatch(static fn($method, $payload) => telegram($method, $payload, null, false), languagechange());
