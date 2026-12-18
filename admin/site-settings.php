<?php
declare(strict_types=1);
require __DIR__.'/common.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    echo '{"error":"method_not_allowed"}';
    exit;
}
try {
    $dir=privateDir();
    $settings=$dir ? loadSiteSettings($dir) : defaultSiteSettings();
    echo json_encode(['settings'=>$settings],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch (Throwable $ex) {
    http_response_code(503);
    echo '{"error":"unavailable"}';
}
