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
        ['id'=>'football','name'=>'KHAIB FOOTBALL MANAGER','subtitle'=>'Управление футбольным клубом','description'=>'Выбирайте состав и тактику на матч, находите усиление на трансферном рынке и готовьте игроков в молодёжке и академии.','url'=>'https://football.khaib.ru/','image'=>'project-khaib-football.svg','category'=>'games','order'=>20,'visible'=>true],
        ['id'=>'quiz','name'=>'Исламская викторина','subtitle'=>'Игра: вопросы и ответы','description'=>'Игра с вопросами и вариантами ответов на тему ислама.','url'=>'https://game.dagstudio.ru/','image'=>'project-islam-quiz.svg','category'=>'games','order'=>30,'visible'=>true],
        ['id'=>'player','name'=>'KHAIB Player','subtitle'=>'Музыка и плейлисты','description'=>'Найдите трек, соберите плейлист и управляйте очередью воспроизведения. Плеер доступен в браузере и на Android.','url'=>'https://pl.khaib.ru/','image'=>'project-khaib-player.svg','category'=>'apps','order'=>40,'visible'=>true],
    ];
}
function categories(): array { return ['education'=>'Образование','cms'=>'CMS','games'=>'Игры','apps'=>'Приложения']; }
function images(): array { return ['project1.webp','project2.webp','project3.webp','project4.webp','project-cms-dagstudio.svg','project-islam-quiz.svg','project-khaib-football.svg','project-khaib-player.svg','kh-only.webp']; }
function defaultSiteSettings(): array {
    return [
        'pageTitle'=>'KHAIBULAEV WEB STUDIO — Профессиональные веб-решения',
        'metaDescription'=>'KHAIBULAEV WEB STUDIO — профессиональные сайты, веб-приложения, дизайн и цифровые решения для бизнеса.',
        'brandName'=>'KHAIBULAEV',
        'brandSubtitle'=>'WEB STUDIO',
        'heroKicker'=>'ИДЕИ → ДИЗАЙН → РАЗРАБОТКА → РЕЗУЛЬТАТ',
        'heroHeadline'=>"ПРОФЕССИОНАЛЬНЫЕ ВЕБ-РЕШЕНИЯ\nДЛЯ ВАШЕГО БИЗНЕСА",
        'heroDescription'=>'Создаём современные сайты, веб-приложения и цифровые решения, которые приносят результат.',
        'contactLead'=>'ЕСТЬ ИДЕЯ?',
        'contactAccent'=>'ДАВАЙТЕ СОЗДАДИМ.',
        'contactDescription'=>'Опишите свою задачу, а мы подготовим направление для обсуждения проекта.',
        'formTitle'=>'ОБСУДИМ ПРОЕКТ',
        'formDescription'=>'Оставьте контакт — обращение появится у нас в панели управления.',
        'submitLabel'=>'Отправить обращение'
    ];
}
function loadSiteSettings(string $dir): array {
    $file=$dir.'/settings.json';
    if (!is_file($file)) return defaultSiteSettings();
    $raw=file_get_contents($file);
    if ($raw===false) throw new RuntimeException('Чтение настроек недоступно.');
    $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($data) || array_is_list($data)) throw new RuntimeException('Некорректные настройки сайта.');
    $settings=[];
    foreach (defaultSiteSettings() as $key=>$fallback) {
        if (!array_key_exists($key,$data)) { $settings[$key]=$fallback; continue; }
        if (!is_string($data[$key])) throw new RuntimeException('Некорректные настройки сайта.');
        $settings[$key]=$data[$key];
    }
    return $settings;
}
function siteSettingsFromPost(array $post): array {
    $limits=[
        'pageTitle'=>120,'metaDescription'=>320,'brandName'=>50,'brandSubtitle'=>50,
        'heroKicker'=>180,'heroHeadline'=>200,'heroDescription'=>600,
        'contactLead'=>80,'contactAccent'=>120,'contactDescription'=>400,
        'formTitle'=>100,'formDescription'=>400,'submitLabel'=>80
    ];
    $settings=[];
    foreach ($limits as $key=>$limit) $settings[$key]=cleanText($post[$key]??null,$limit);
    return $settings;
}
function loadInquiries(string $dir): array {
    $file=$dir.'/inquiries.json';
    if (!is_file($file)) return [];
    $raw=file_get_contents($file);
    if ($raw===false) throw new RuntimeException('Чтение обращений недоступно.');
    $rows=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($rows) || !array_is_list($rows)) throw new RuntimeException('Некорректные данные обращений.');
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['id']??null) || !is_string($row['name']??null) || !is_string($row['contact']??null) || !is_string($row['service']??null) || !is_string($row['message']??null) || !is_int($row['created_at']??null) || !is_bool($row['read']??null)) {
            throw new RuntimeException('Некорректные данные обращений.');
        }
    }
    return $rows;
}
function sortedInquiries(array $rows): array {
    usort($rows,static fn($a,$b)=>$b['created_at']<=>$a['created_at']);
    return $rows;
}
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
