<?php
declare(strict_types=1);
header('X-KC-Studio-Guard: 1');
header('Cache-Control: no-store');
require_once __DIR__.'/kc-studio-guard.php';
kc_studio_guard();
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__.'/index.html');
