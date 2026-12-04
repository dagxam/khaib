<?php
declare(strict_types=1);

function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function privateDir(): ?string {
    $root = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $dir = realpath(dirname(__DIR__, 2) . '/khaib-private');
    if (!$root || !$dir || !is_dir($dir) || $dir === $root || str_starts_with($dir . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) return null;
    return $dir;
}
function defaults(): array {
    return [
        ['id'=>'urovia','name'=>'UROVIA','subtitle'=>'Образовательная платформа','description'=>'Цифровая платформа для заданий, тестирования и работы с результатами обучения.','url'=>'https://urovia.ru/','image'=>'project1.webp','category'=>'education','order'=>10,'visible'=>true],
        ['id'=>'cms','name'=>'CMS DAGSTUDIO','subtitle'=>'Система управления сайтами','description'=>'Система управления сайтами с административной панелью.','url'=>'http://cms.dagstudio.ru/','image'=>'project-cms-dagstudio.svg','category'=>'cms','order'=>20,'visible'=>true],
        ['id'=>'quiz','name'=>'Исламская викторина','subtitle'=>'Игра: вопросы и ответы','description'=>'Игра с вопросами и вариантами ответов на тему ислама.','url'=>'https://game.dagstudio.ru/','image'=>'project-islam-quiz.svg','category'=>'games','order'=>30,'visible'=>true],
        ['id'=>'player','name'=>'KHAIB PLAYER','subtitle'=>'Музыкальный плеер','description'=>'Музыкальный веб-плеер с адаптивным интерфейсом и подборками треков.','url'=>'https://pl.dagstudio.ru/','image'=>'project4.webp','category'=>'apps','order'=>40,'visible'=>true],
    ];
}
function categories(): array { return ['education'=>'Образование','cms'=>'CMS','games'=>'Игры','apps'=>'Приложения']; }
function images(): array { return ['project1.webp','project2.webp','project3.webp','project4.webp','project-cms-dagstudio.svg','project-islam-quiz.svg','kh-only.webp']; }
function loadProjects(string $dir): array {
    $file = $dir . '/projects.json';
    if (!is_file($file)) return defaults();
    $raw = file_get_contents($file);
    if ($raw === false) throw new RuntimeException('Чтение данных недоступно.');
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !array_is_list($data)) throw new RuntimeException('Некорректные данные.');
    return $data;
}
function sorted(array $rows): array {
    usort($rows, static fn($a,$b)=>($a['order'] <=> $b['order']) ?: strcmp($a['id'],$b['id']));
    return $rows;
}
function lockRun(string $dir,string $name,callable $fn) {
    $f = fopen($dir . '/' . $name . '.lock','c');
    if (!$f) throw new RuntimeException('Хранилище недоступно.');
    try {
        if (!flock($f,LOCK_EX)) throw new RuntimeException('Хранилище занято.');
        return $fn();
    } finally { flock($f,LOCK_UN); fclose($f); }
}
function writeJson(string $dir,string $name,array $data): void {
    $tmp = tempnam($dir, '.tmp-');
    if ($tmp === false) throw new RuntimeException('Не удалось создать файл.');
    try {
        chmod($tmp,0600);
        $json = json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        if (file_put_contents($tmp,$json) === false || !rename($tmp,$dir.'/'.$name.'.json')) throw new RuntimeException('Не удалось сохранить данные.');
    } finally { if (is_file($tmp)) unlink($tmp); }
}
function cleanText($value,int $limit,bool $required=true): string {
    if (!is_string($value) || !preg_match('//u',$value)) throw new InvalidArgumentException('Некорректное поле.');
    $value=trim($value);
    if (($required && $value==='') || strlen($value)>$limit*4 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$value)) throw new InvalidArgumentException('Проверьте длину и содержимое полей.');
    return $value;
}
function projectFromPost(array $p,string $id): array {
    $name=cleanText($p['name']??null,100);
    $subtitle=cleanText($p['subtitle']??null,150);
    $description=cleanText($p['description']??null,1000);
    $url=cleanText($p['url']??null,500);
    if (strlen($url)>2000 || !filter_var($url,FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true) || parse_url($url,PHP_URL_USER)!==null || parse_url($url,PHP_URL_PASS)!==null) throw new InvalidArgumentException('Укажите корректную ссылку HTTP/HTTPS.');
    $image=$p['image']??'';
    $category=$p['category']??'';
    if (!in_array($image,images(),true) || !is_string($category) || !isset(categories()[$category])) throw new InvalidArgumentException('Выберите категорию и изображение.');
    $order=filter_var($p['order']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>9999]]);
    if ($order===false) throw new InvalidArgumentException('Порядок должен быть от 0 до 9999.');
    return compact('id','name','subtitle','description','url','image','category','order')+['visible'=>($p['visible']??'')==='1'];
}
