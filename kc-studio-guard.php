<?php
declare(strict_types=1);
// Fixed, read-only integration for the authorized KHAIBULAEV studio.
function kc_studio_guard(): void {
    if(PHP_SAPI==='cli'||headers_sent()||!function_exists('curl_init'))return;
    $cache=dirname(__DIR__).'/.kc-studio-khaib-status-v1.json';
    $now=time();$state=null;
    $raw=!is_link($cache)?@file_get_contents($cache,false,null,0,800000):false;
    if(is_string($raw)){$v=json_decode($raw,true);if(is_array($v)&&is_int($v['saved_at']??null)&&in_array($v['state']??'',['active','expired','suspended','unset'],true)&&$v['saved_at']<=$now&&$v['saved_at']>=$now-900)$state=$v;}
    if(!$state||$state['saved_at']<$now-60){
        $ch=curl_init('https://control.khaib.ru/cabinet.php?task=studio_status');$body='';
        curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>3,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROXY=>'',CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$body):int{if(strlen($body)+strlen($chunk)>800000)return 0;$body.=$chunk;return strlen($chunk);}]);
        $ok=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
        if($ok!==false&&$code===200){$v=json_decode($body,true);if(is_array($v)&&is_bool($v['paired']??null)&&in_array($v['state']??'',['active','expired','suspended','unset'],true)&&array_key_exists('expires_at',$v)&&($v['expires_at']===null||is_int($v['expires_at']))){
            $state=['state'=>$v['paired']?$v['state']:'unset','expires_at'=>$v['paired']?$v['expires_at']:null,'saved_at'=>$now,'brand'=>is_array($v['brand']??null)?$v['brand']:[]];
            $tmp=$cache.'.'.bin2hex(random_bytes(8));$mask=umask(0077);
            try{if(@file_put_contents($tmp,json_encode($state),LOCK_EX)!==false){@chmod($tmp,0600);@rename($tmp,$cache);}}finally{if(is_file($tmp))@unlink($tmp);umask($mask);}
        }}
    }
    $c=[];
    // Fail open after 15 min of API outage: a control-service failure must not take a client site offline indefinitely.
    if(!$state)return;
    $expired=$state['state']==='expired'||($state['state']==='active'&&is_int($state['expires_at'])&&$state['expires_at']<=$now);
    if(!$expired&&$state['state']!=='suspended')return;
    http_response_code(503);header('Cache-Control: no-store, private');header('Retry-After: 300');header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; frame-ancestors 'none'");
    $brand=is_array($state['brand']??null)?$state['brand']:[];
    $title=(string)($brand[$expired?'expired_title':'suspended_title']??($expired?'Срок обслуживания сайта истёк':'Обслуживание сайта приостановлено'));
    $message=(string)($brand[$expired?'expired_text':'suspended_text']??($expired?'Для возобновления работы необходимо продлить и оплатить обслуживание.':'Для возобновления работы обратитесь к администратору.'));
    $name=(string)($brand['name']??'KHAIB CONTROL');$accent=preg_match('/^#[a-f0-9]{6}$/iD',(string)($brand['accent']??''))?$brand['accent']:'#e4b27c';
    $contact=(string)($c['contact']??$brand['contact']??'Свяжитесь с администратором сайта.');
    $safe=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $url=(string)($brand['payment_url']??'');$parts=parse_url($url);
    if(!filter_var($url,FILTER_VALIDATE_URL)||!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass']))$url='';
    $logo=(string)($brand['logo']??'');$png=strlen($logo)<=700000?base64_decode($logo,true):false;
    $image=is_string($png)&&str_starts_with($png,"\x89PNG\r\n\x1a\n")?'<img class="logo" alt="" src="data:image/png;base64,'.$safe($logo).'">':'<div class="symbol" aria-hidden="true">⌛</div>';
    $date='';if(is_int($state['expires_at']??null))$date=(new DateTimeImmutable('@'.($state['expires_at']-1)))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y');
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>'.$safe($title).' — '.$safe($name).'</title><style>:root{--accent:'.$accent.'}*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:radial-gradient(ellipse at 50% 0%,color-mix(in srgb,var(--accent) 14%,#101215),#101215 65%);color:#f1f3f5;font:16px/1.65 system-ui,sans-serif;padding:20px}main{width:min(100%,580px);background:#191c21;border:1px solid #34383e;border-radius:24px;padding:clamp(24px,6vw,44px);box-shadow:0 25px 90px #0005;text-align:center}.logo,.symbol{width:76px;height:76px;margin:0 auto 18px;border-radius:20px;object-fit:contain}.symbol{display:grid;place-items:center;background:#282b31;color:var(--accent);font-size:32px}b{display:block;color:var(--accent);letter-spacing:.05em;font-size:15px;overflow-wrap:anywhere}.status{display:inline-block;border:1px solid #4c4441;padding:5px 12px;border-radius:99px;font-size:11px;color:#e7c8b2;margin:20px 0 4px}h1{font-size:clamp(26px,5vw,38px);line-height:1.15;letter-spacing:-.035em;margin:14px 0}p{color:#c0c6cf;overflow-wrap:anywhere}.date{border:1px solid #373b43;background:#14171b;border-radius:12px;padding:12px;margin:24px 0;font-size:14px}.date strong{color:#fff}.pay{display:block;background:var(--accent);color:#fff;background:#292c32;border:2px solid var(--accent);border-radius:12px;padding:14px;text-decoration:none;font-weight:700;margin:20px 0}.pay:hover,.pay:focus-visible{outline:2px solid var(--accent);outline-offset:4px}footer{border-top:1px solid #34383e;padding-top:18px;font-size:13px;color:#a7afba;overflow-wrap:anywhere}</style></head><body><main>'.$image.'<b>'.$safe($name).'</b><span class="status">'.($expired?'ТРЕБУЕТСЯ ПРОДЛЕНИЕ':'ОБСЛУЖИВАНИЕ ПРИОСТАНОВЛЕНО').'</span><h1>'.$safe($title).'</h1><p>'.$safe($message).'</p>'.($date!==''?'<div class="date">Срок обслуживания по <strong>'.$safe($date).'</strong></div>':'').($url!==''&&$expired?'<a class="pay" href="'.$safe($url).'" rel="noopener noreferrer">Оплатить обслуживание</a>':'').'<footer>'.$safe($contact).'</footer></main></body></html>';exit;
}
