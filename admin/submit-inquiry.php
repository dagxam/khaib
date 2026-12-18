<?php
declare(strict_types=1);
require __DIR__.'/common.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function inquiryReply(int $status,array $body): never {
    http_response_code($status);
    echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD']!=='POST') {
    header('Allow: POST');
    inquiryReply(405,['ok'=>false,'error'=>'method_not_allowed']);
}
$origin=(string)($_SERVER['HTTP_ORIGIN']??'');
if ($origin!=='') {
    $originHost=strtolower((string)parse_url($origin,PHP_URL_HOST));
    $requestHost=strtolower((string)preg_replace('/:\\d+$/','',(string)($_SERVER['HTTP_HOST']??'')));
    if ($originHost==='' || $requestHost==='' || !hash_equals($requestHost,$originHost)) {
        inquiryReply(403,['ok'=>false,'error'=>'Запрос отклонён.']);
    }
}
$contentType=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]));
if ($contentType!=='application/json') inquiryReply(415,['ok'=>false,'error'=>'Неверный формат запроса.']);
if ((int)($_SERVER['CONTENT_LENGTH']??0)>12000) inquiryReply(413,['ok'=>false,'error'=>'Слишком большой запрос.']);
$raw=file_get_contents('php://input');
if ($raw===false || strlen($raw)>12000) inquiryReply(413,['ok'=>false,'error'=>'Слишком большой запрос.']);
try { $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR); }
catch (Throwable $ex) { inquiryReply(400,['ok'=>false,'error'=>'Не удалось прочитать обращение.']); }
if (!is_array($data) || array_is_list($data)) inquiryReply(400,['ok'=>false,'error'=>'Не удалось прочитать обращение.']);
$honeypot=$data['website']??'';
if (!is_string($honeypot)) inquiryReply(400,['ok'=>false,'error'=>'Не удалось прочитать обращение.']);
if (trim($honeypot)!=='') inquiryReply(202,['ok'=>true,'message'=>'Спасибо! Обращение отправлено.']);

try {
    $name=cleanText($data['name']??null,100);
    $contact=cleanText($data['contact']??null,200);
    $service=cleanText($data['service']??null,100);
    $message=cleanText($data['message']??'',3000,false);
} catch (InvalidArgumentException $ex) {
    inquiryReply(422,['ok'=>false,'error'=>$ex->getMessage()]);
}
$services=['Сайт для бизнеса','Интернет-магазин','Веб-приложение','Дизайн и брендинг','Другое'];
if (!in_array($service,$services,true)) inquiryReply(422,['ok'=>false,'error'=>'Выберите услугу из списка.']);
if (($data['consent']??false)!==true) inquiryReply(422,['ok'=>false,'error'=>'Подтвердите согласие на обработку контактных данных.']);

$dir=privateDir();
if (!$dir || !is_writable($dir)) inquiryReply(503,['ok'=>false,'error'=>'Форма временно недоступна. Попробуйте позже.']);
try {
    $config=json_decode((string)file_get_contents($dir.'/config.json'),true,512,JSON_THROW_ON_ERROR);
} catch (Throwable $ex) {
    inquiryReply(503,['ok'=>false,'error'=>'Форма временно недоступна. Попробуйте позже.']);
}
$hash=is_array($config) && is_string($config['password_hash']??null) ? $config['password_hash'] : '';
if (!password_get_info($hash)['algo']) inquiryReply(503,['ok'=>false,'error'=>'Форма временно недоступна. Попробуйте позже.']);

$now=time();
$source=(string)($_SERVER['REMOTE_ADDR']??'unknown');
$sourceKey=hash_hmac('sha256',$source,$hash);
try {
    $allowed=lockRun($dir,'inquiry-rate',function() use($dir,$sourceKey,$now) {
        $file=$dir.'/inquiry-rate.json';
        $stored=is_file($file)?json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR):[];
        if (!is_array($stored)) throw new RuntimeException('Rate limit storage is invalid.');
        $recent=[];
        foreach ($stored as $key=>$times) {
            if (!is_string($key) || !is_array($times)) continue;
            $times=array_values(array_filter($times,static fn($time)=>is_int($time)&&$time>$now-900));
            if ($times) $recent[$key]=$times;
        }
        $mine=$recent[$sourceKey]??[];
        if (count($mine)>=5) return false;
        $mine[]=$now;
        $recent[$sourceKey]=$mine;
        if (count($recent)>2000) $recent=array_slice($recent,-2000,null,true);
        writeJson($dir,'inquiry-rate',$recent);
        return true;
    });
    if (!$allowed) inquiryReply(429,['ok'=>false,'error'=>'Слишком много обращений. Попробуйте позже.']);
    $entry=[
        'id'=>bin2hex(random_bytes(12)),
        'name'=>$name,
        'contact'=>$contact,
        'service'=>$service,
        'message'=>$message,
        'created_at'=>$now,
        'read'=>false
    ];
    lockRun($dir,'inquiries',function() use($dir,$entry) {
        $rows=loadInquiries($dir);
        $rows[]=$entry;
        if (count($rows)>500) $rows=array_slice($rows,-500);
        writeJson($dir,'inquiries',$rows);
    });
} catch (Throwable $ex) {
    inquiryReply(503,['ok'=>false,'error'=>'Не удалось сохранить обращение. Попробуйте позже.']);
}
inquiryReply(201,['ok'=>true,'message'=>'Спасибо! Обращение отправлено. Мы свяжемся с вами.']);
