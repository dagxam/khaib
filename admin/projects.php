<?php
declare(strict_types=1);
require __DIR__.'/common.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
try {
    $dir=privateDir();
    if (!$dir || !is_file($dir.'/projects.json')) { http_response_code(404); echo '{"configured":false}'; exit; }
    $rows=sorted(loadProjects($dir));
    $out=[];
    foreach($rows as $p) {
        if (($p['visible']??false)!==true) continue;
        $out[]=array_intersect_key($p,array_flip(['name','subtitle','description','url','image','category']));
    }
    echo json_encode(['projects'=>$out],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch(Throwable $ex) { http_response_code(503); echo '{"error":"unavailable"}'; }
