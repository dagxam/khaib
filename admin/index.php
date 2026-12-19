<?php
declare(strict_types=1);
require __DIR__.'/common.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$dir=privateDir();
$config=$dir && is_file($dir.'/config.json') ? json_decode((string)file_get_contents($dir.'/config.json'),true) : null;
$hash=is_array($config) && is_string($config['password_hash']??null) ? $config['password_hash'] : '';
$login=is_array($config) && is_string($config['username']??null) ? $config['username'] : 'admin';
if (!$dir) {
    $candidate=dirname(__DIR__,2).'/khaib-private';
    $root=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
    $parent=realpath(dirname($candidate));
    if ($root && $parent && !is_link($candidate) && $parent!==$root && !str_starts_with($parent.DIRECTORY_SEPARATOR,$root.DIRECTORY_SEPARATOR)) {
        if (!file_exists($candidate)) @mkdir($candidate,0700);
        $dir=privateDir();
    }
}
if (!$dir || !is_writable($dir) || !password_get_info($hash)['algo']) {
    http_response_code(503);
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><link rel="stylesheet" href="/assets/admin.css?v=4"><title>KHAIB / Администрирование</title>
  <link rel="icon" type="image/webp" href="/assets/kh-only.webp?v=20261219b">
  </head><body class="auth-view"><main class="auth auth-setup"><img src="/assets/logo-khaibulaev-original.webp" alt="KHAIB" width="240"><span class="eyebrow">НАСТРОЙКА ДОСТУПА</span><h1>Панель ещё не настроена</h1><p>Вход отключён до настройки защищённого хранилища.</p><a href="/">← Вернуться на сайт</a></main></body></html>';
    exit;
}
ini_set('session.use_strict_mode','1');
ini_set('session.use_only_cookies','1');
session_name('KHAIB_ADMIN');
session_set_cookie_params(['lifetime'=>0,'path'=>'/admin/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_start();
$version=hash('sha256',$hash."\0".$login);
if (isset($_SESSION['admin']) && (($_SESSION['version']??'')!==$version || time()-(int)($_SESSION['last']??0)>1800)) {
    $_SESSION=[]; session_regenerate_id(true);
}
$logged=($_SESSION['admin']??false)===true;
if ($logged) $_SESSION['last']=time();
$_SESSION['csrf']??=bin2hex(random_bytes(32));
$error=''; $notice=(string)($_SESSION['notice']??''); unset($_SESSION['notice']);
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $csrf=$_POST['csrf']??null;
    if (!is_string($csrf) || !hash_equals($_SESSION['csrf'],$csrf)) { http_response_code(403); exit('Запрос отклонён. Обновите страницу.'); }
    $action=$_POST['action']??'';
    try {
        if ($action==='login' && !$logged) {
            $user=$_POST['username']??''; $pass=$_POST['password']??'';
            $ok=lockRun($dir,'attempts',function() use($dir,$user,$pass,$login,$hash) {
                $file=$dir.'/attempts.json'; $now=time();
                $attempts=is_file($file)?json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR):[];
                if (!is_array($attempts)) throw new RuntimeException('Хранилище недоступно.');
                $attempts=array_values(array_filter($attempts,static fn($t)=>is_int($t)&&$t>$now-300));
                if (count($attempts)>=10) return false;
                $attempts[]=$now; writeJson($dir,'attempts',$attempts);
                $valid=is_string($pass)&&strlen($pass)<=1024&&password_verify($pass,$hash);
                return $valid && is_string($user) && hash_equals($login,$user);
            });
            if (!$ok) { http_response_code(401); $error='Неверные данные или слишком много попыток. Попробуйте позже.'; }
            else {
                session_regenerate_id(true);
                $_SESSION=['admin'=>true,'version'=>$version,'last'=>time(),'csrf'=>bin2hex(random_bytes(32))];
                header('Location: /admin/',true,303); exit;
            }
        } elseif ($logged && $action==='logout') {
            $_SESSION=[]; session_destroy();
            setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>'/admin/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
            header('Location: /admin/',true,303); exit;
        } elseif ($logged && $action==='change_account' && isset($_POST['generate_password'])) {
            $_SESSION['generated_password']=bin2hex(random_bytes(16));
            header('Location: /admin/#account',true,303); exit;
        } elseif ($logged && $action==='change_account') {
            $user=$_POST['username']??null; $current=$_POST['current_password']??null; $pass=$_POST['password']??null;
            if (!is_string($user)||!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D',$user)||!is_string($current)||strlen($current)>1024||!is_string($pass)||strlen($pass)<12||strlen($pass)>72||str_contains($pass,chr(0))||$pass!==($_POST['confirm']??null)) throw new InvalidArgumentException('Проверьте логин и новый пароль (12–72 байта).');
            lockRun($dir,'config',function() use($dir,$user,$current,$pass,$version) {
                $cfg=json_decode((string)file_get_contents($dir.'/config.json'),true,512,JSON_THROW_ON_ERROR);
                if (!is_array($cfg)||!is_string($cfg['password_hash']??null)||!is_string($cfg['username']??null)||!hash_equals($version,hash('sha256',$cfg['password_hash']."\0".$cfg['username']))||!password_verify($current,$cfg['password_hash'])) throw new InvalidArgumentException('Текущий пароль неверен или сеанс устарел.');
                $cfg['username']=$user; $cfg['password_hash']=password_hash($pass,PASSWORD_DEFAULT);
                writeJson($dir,'config',$cfg);
            });
            $_SESSION=[]; session_regenerate_id(true);
            header('Location: /admin/',true,303); exit;
        } elseif ($logged && $action==='save_settings') {
            lockRun($dir,'settings',function() use($dir) {
                $current=loadSiteSettings($dir);
                $revision=$_POST['settings_revision']??'';
                $expected=hash('sha256',json_encode($current,JSON_THROW_ON_ERROR));
                if (!is_string($revision)||!hash_equals($expected,$revision)) throw new InvalidArgumentException('Настройки уже изменились. Обновите страницу.');
                writeJson($dir,'settings',siteSettingsFromPost($_POST));
            });
            $_SESSION['notice']='Настройки шаблона сохранены.';
            header('Location: /admin/#settings',true,303); exit;
        } elseif ($logged && in_array($action,['toggle_inquiry','delete_inquiry'],true)) {
            lockRun($dir,'inquiries',function() use($dir,$action) {
                $rows=loadInquiries($dir);
                $revision=$_POST['inquiry_revision']??'';
                $expected=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
                if (!is_string($revision)||!hash_equals($expected,$revision)) throw new InvalidArgumentException('Обращения уже изменились. Обновите страницу.');
                $id=$_POST['id']??'';
                $found=false;
                foreach ($rows as $key=>$row) {
                    if (!is_string($id)||!hash_equals($row['id'],$id)) continue;
                    $found=true;
                    if ($action==='delete_inquiry') unset($rows[$key]);
                    else $rows[$key]['read']=!$row['read'];
                    break;
                }
                if (!$found) throw new InvalidArgumentException('Обращение не найдено.');
                writeJson($dir,'inquiries',array_values($rows));
            });
            $_SESSION['notice']=$action==='delete_inquiry'?'Обращение удалено.':'Статус обращения изменён.';
            header('Location: /admin/#inquiries',true,303); exit;
        } elseif ($logged && in_array($action,['save','delete','add'],true)) {
            lockRun($dir,'projects',function() use($dir,$action) {
                $rows=loadProjects($dir);
                $id=$_POST['id']??'';
                $revision=$_POST['revision']??'';
                if (!is_string($revision)||!hash_equals(hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR)),$revision)) throw new InvalidArgumentException('Данные уже изменились. Обновите страницу.');
                if ($action==='add') {
                    if (count($rows)>=100) throw new InvalidArgumentException('Достигнут лимит проектов.');
                    $rows[]=projectFromPost($_POST,bin2hex(random_bytes(12)));
                } else {
                    $found=false;
                    foreach ($rows as $key=>$row) {
                        if ($row['id']!==$id) continue;
                        $found=true;
                        if ($action==='delete') unset($rows[$key]); else $rows[$key]=projectFromPost($_POST,$id);
                        break;
                    }
                    if (!$found) throw new InvalidArgumentException('Проект не найден.');
                }
                writeJson($dir,'projects',array_values($rows));
            });
            $_SESSION['notice']='Изменения сохранены.';
            header('Location: /admin/',true,303); exit;
        } else { http_response_code(403); exit('Действие недоступно.'); }
    } catch (InvalidArgumentException $ex) { $error=$ex->getMessage(); }
    catch (Throwable $ex) { http_response_code(500); $error='Операция не выполнена. Проверьте настройки хранилища.'; }
}
function csrf(): string { return '<input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">'; }
$rows=[]; $revision=''; $canEdit=true;
$settings=defaultSiteSettings(); $settingsRevision=hash('sha256',json_encode($settings,JSON_THROW_ON_ERROR)); $canEditSettings=true;
$inquiries=[]; $inquiryRevision=hash('sha256',json_encode($inquiries,JSON_THROW_ON_ERROR)); $canManageInquiries=true;
if ($logged) {
    try { $raw=loadProjects($dir); $revision=hash('sha256',json_encode($raw,JSON_THROW_ON_ERROR)); $rows=sorted($raw); }
    catch(Throwable $ex) { $error='Не удалось прочитать проекты. Сохранение отключено.'; $canEdit=false; }
    try { $settings=loadSiteSettings($dir); $settingsRevision=hash('sha256',json_encode($settings,JSON_THROW_ON_ERROR)); }
    catch(Throwable $ex) { $error='Не удалось прочитать настройки шаблона.'; $canEditSettings=false; }
    try { $inquiryRows=loadInquiries($dir); $inquiryRevision=hash('sha256',json_encode($inquiryRows,JSON_THROW_ON_ERROR)); $inquiries=sortedInquiries($inquiryRows); }
    catch(Throwable $ex) { $error='Не удалось прочитать обращения.'; $canManageInquiries=false; }
}
$inquiryFilter=$_GET['status']??'all';
if (!is_string($inquiryFilter) || !in_array($inquiryFilter,['all','unread','read'],true)) $inquiryFilter='all';
$inquirySearch=$_GET['q']??'';
if (!is_string($inquirySearch)) $inquirySearch='';
$inquirySearch=trim(substr($inquirySearch,0,240));
$inquiryUnreadCount=count(array_filter($inquiries,static fn($item)=>!$item['read']));
$inquiryReadCount=count($inquiries)-$inquiryUnreadCount;
$visibleInquiries=array_values(array_filter($inquiries,static function($item) use($inquiryFilter,$inquirySearch) {
    if ($inquiryFilter==='unread' && $item['read']) return false;
    if ($inquiryFilter==='read' && !$item['read']) return false;
    if ($inquirySearch==='') return true;
    $haystack=implode(' ',[$item['name'],$item['contact'],$item['service'],$item['message']]);
    if (function_exists('mb_stripos')) return mb_stripos($haystack,$inquirySearch,0,'UTF-8')!==false;
    return stripos($haystack,$inquirySearch)!==false;
}));
function fields(array $p): void { ?>
<label>Название<input name="name" required maxlength="100" value="<?=e($p['name'])?>"></label>
<label>Краткая подпись<input name="subtitle" required maxlength="150" value="<?=e($p['subtitle'])?>"></label>
<label class="wide">Описание<textarea name="description" required maxlength="1000" rows="3"><?=e($p['description'])?></textarea></label>
<label class="wide">Ссылка<input name="url" type="url" required maxlength="500" value="<?=e($p['url'])?>"></label>
<label>Категория<select name="category"><?php foreach(categories() as $k=>$v):?><option value="<?=e($k)?>" <?=$k===$p['category']?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></label>
<label>Изображение<select name="image"><?php foreach(images() as $v):?><option value="<?=e($v)?>" <?=$v===$p['image']?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></label>
<label>Порядок<input type="number" name="order" min="0" max="9999" required value="<?=e((string)$p['order'])?>"></label>
<label class="check"><input type="checkbox" name="visible" value="1" <?=$p['visible']?'checked':''?>> Показывать на сайте</label>
<?php } ?>
<?php function settingsFields(array $s): void { ?>
<div class="field-group wide"><span>01 / ПОИСК И SEO</span><strong>Как сайт отображается в браузере и поиске</strong></div>
<label class="wide">Заголовок вкладки браузера<input name="pageTitle" required maxlength="120" value="<?=e($s['pageTitle'])?>"></label>
<label class="wide">Описание для поисковых систем<textarea name="metaDescription" required maxlength="320" rows="2"><?=e($s['metaDescription'])?></textarea></label>
<div class="field-group wide"><span>02 / ФИРМЕННЫЙ СТИЛЬ</span><strong>Название и подпись студии</strong></div>
<label>Название студии<input name="brandName" required maxlength="50" value="<?=e($s['brandName'])?>"></label>
<label>Подпись под названием<input name="brandSubtitle" required maxlength="50" value="<?=e($s['brandSubtitle'])?>"></label>
<div class="field-group wide"><span>03 / ПЕРВЫЙ ЭКРАН</span><strong>Главный заголовок и описание</strong></div>
<label class="wide">Строка над первым экраном<textarea name="heroKicker" required maxlength="180" rows="2"><?=e($s['heroKicker'])?></textarea></label>
<label class="wide">Заголовок первого экрана<textarea name="heroHeadline" required maxlength="200" rows="2"><?=e($s['heroHeadline'])?></textarea><small>Для переноса на новую строку нажмите Enter.</small></label>
<label class="wide">Описание первого экрана<textarea name="heroDescription" required maxlength="600" rows="3"><?=e($s['heroDescription'])?></textarea></label>
<div class="field-group wide"><span>04 / КОНТАКТНЫЙ БЛОК</span><strong>Текст секции «Контакты»</strong></div>
<label>Первая строка блока контактов<input name="contactLead" required maxlength="80" value="<?=e($s['contactLead'])?>"></label>
<label>Акцентная строка блока контактов<input name="contactAccent" required maxlength="120" value="<?=e($s['contactAccent'])?>"></label>
<label class="wide">Описание блока контактов<textarea name="contactDescription" required maxlength="400" rows="2"><?=e($s['contactDescription'])?></textarea></label>
<div class="field-group wide"><span>05 / ФОРМА ОБРАЩЕНИЯ</span><strong>Заголовок, пояснение и кнопка заявки</strong></div>
<label>Заголовок формы<input name="formTitle" required maxlength="100" value="<?=e($s['formTitle'])?>"></label>
<label>Текст кнопки отправки<input name="submitLabel" required maxlength="80" value="<?=e($s['submitLabel'])?>"></label>
<label class="wide">Текст перед формой<textarea name="formDescription" required maxlength="400" rows="2"><?=e($s['formDescription'])?></textarea></label>
<?php } ?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>KHAIB / Администрирование</title>
  <link rel="icon" type="image/webp" href="/assets/kh-only.webp?v=20261219b">
  <link rel="stylesheet" href="/assets/admin.css?v=4">
</head>
<body class="<?=$logged?'admin-view':'auth-view'?>">
<?php if (!$logged): ?>
<main class="auth">
  <img src="/assets/logo-khaibulaev-original.webp" alt="KHAIB" width="240">
  <span class="eyebrow">ЗАЩИЩЁННЫЙ ДОСТУП</span>
  <h1>Администрирование</h1>
  <p>Войдите, чтобы обновлять портфолио и управлять опубликованными проектами.</p>
  <?php if($error):?><p class="error" role="alert"><?=e($error)?></p><?php endif;?>
  <form method="post">
    <?=csrf()?>
    <input type="hidden" name="action" value="login">
    <label>Логин<input name="username" required autocomplete="username" maxlength="100"></label>
    <label>Пароль<input type="password" name="password" required autocomplete="current-password" maxlength="256"></label>
    <button type="submit">Войти в панель</button>
  </form>
  <a href="/">← Вернуться на сайт</a>
</main>
<?php else: ?>
<div class="shell">
  <aside aria-label="Навигация панели управления">
    <img src="/assets/logo-khaibulaev-original.webp" alt="KHAIBULAEV WEB STUDIO" width="190">
    <span class="eyebrow">ПАНЕЛЬ УПРАВЛЕНИЯ</span>
    <nav aria-label="Разделы панели">
      <a href="#overview">Обзор</a>
      <a href="#projects">Проекты</a>
      <a href="#settings">Настройки шаблона</a>
      <a href="#account">Безопасность</a>
      <a href="#inquiries">Онлайн-обращения</a>
      <a href="#new">Добавить проект</a>
      <a href="/">Открыть сайт</a>
    </nav>
    <form method="post" class="logout">
      <?=csrf()?>
      <input type="hidden" name="action" value="logout">
      <button class="secondary" type="submit">Выйти</button>
    </form>
  </aside>
  <main class="dashboard">
    <header class="dashboard-header" id="overview">
      <div>
        <span class="eyebrow">KHAIB / CONTROL CENTER</span>
        <h1>Управление сайтом<span class="title-dot">.</span></h1>
        <p>Тексты страницы, портфолио и обращения клиентов.</p>
      </div>
      <?php if($canEdit):?><a class="top-action" href="#new"><span aria-hidden="true">+</span> Новый проект <b aria-hidden="true">↗</b></a><?php endif;?>
    </header>
    <?php if($error):?><p class="error" role="alert"><?=e($error)?></p><?php endif;?>
    <?php if($notice):?><p class="notice" role="status"><?=e($notice)?></p><?php endif;?>
    <section id="account" class="admin-section">
      <div class="section-heading"><div><span class="eyebrow">ЗАЩИЩЁННЫЙ ДОСТУП</span><h2>Безопасность аккаунта</h2></div></div>
      <p class="section-note">Регистрация закрыта. После изменения данных войдите заново.</p>
      <form method="post" class="fields">
        <?=csrf()?>
        <input type="hidden" name="action" value="change_account">
        <label>Логин<input name="username" required maxlength="64" value="<?=e($login)?>" autocomplete="username"></label>
        <label>Текущий пароль<input type="password" name="current_password" required autocomplete="current-password"></label>
        <?php $generated=(string)($_SESSION['generated_password']??''); unset($_SESSION['generated_password']); ?>
        <?php if($generated!==''):?><p class="wide notice">Новый пароль сгенерирован. Сохраните его в менеджере паролей: <code><?=e($generated)?></code>. Для применения введите текущий пароль и нажмите «Сохранить данные входа».</p><?php endif;?>
        <label>Новый пароль<input type="password" name="password" required minlength="12" autocomplete="new-password" value="<?=e($generated)?>"></label>
        <label>Повторите новый пароль<input type="password" name="confirm" required minlength="12" autocomplete="new-password" value="<?=e($generated)?>"></label>
        <div class="wide actions"><button type="submit" name="generate_password" value="1" formnovalidate class="secondary">Сгенерировать пароль</button><button type="submit">Сохранить данные входа</button></div>
      </form>
    </section>
    <div class="stats" role="group" aria-label="Обзор сайта">
      <div class="stat-card"><span class="stat-label">Всего проектов</span><strong><?=count($rows)?></strong><span class="stat-foot">В портфолио</span></div>
      <div class="stat-card"><span class="stat-label">Опубликовано</span><strong><?=count(array_filter($rows,static fn($p)=>$p['visible']))?></strong><span class="stat-foot">Видно на сайте</span></div>
      <div class="stat-card"><span class="stat-label">Скрыто</span><strong><?=count(array_filter($rows,static fn($p)=>!$p['visible']))?></strong><span class="stat-foot">Не показывается</span></div>
      <div class="stat-card"><span class="stat-label">Новые обращения</span><strong><?=count(array_filter($inquiries,static fn($m)=>!$m['read']))?></strong><span class="stat-foot">Ожидают ответа</span></div>
    </div>
    <?php if($canEdit):?>
    <section id="projects" class="admin-section">
      <div class="section-heading">
        <div><span class="eyebrow">РАЗДЕЛ 01 / КОНТЕНТ</span><h2>Портфолио</h2></div>
        <span class="section-count"><strong><?=count($rows)?></strong> записей</span>
      </div>
      <p class="section-note">Откройте карточку, чтобы изменить детали. Порядок публикации задаётся числом в настройках проекта.</p>
      <?php if($rows):?>
      <div class="project-list">
        <?php foreach($rows as $p):?>
        <details class="project-card">
          <summary>
            <img src="/assets/<?=e($p['image'])?>" alt="">
            <span class="project-info"><strong><?=e($p['name'])?></strong><small><?=e($p['subtitle'])?></small></span>
            <span class="project-category"><?=e(categories()[$p['category']]??'Проект')?></span>
            <span class="tag <?=$p['visible']?'is-live':'is-hidden'?>"><span class="tag-dot" aria-hidden="true"></span><?=$p['visible']?'Опубликован':'Скрыт'?></span>
          </summary>
          <form method="post" class="fields">
            <?=csrf()?>
            <input type="hidden" name="id" value="<?=e($p['id'])?>">
            <input type="hidden" name="revision" value="<?=e($revision)?>">
            <?php fields($p);?>
            <div class="wide actions"><button type="submit" name="action" value="save">Сохранить изменения <span aria-hidden="true">→</span></button></div>
          </form>
          <details class="delete">
            <summary>Удалить этот проект</summary>
            <p>Карточка будет удалена из портфолио. Это действие нельзя отменить.</p>
            <form method="post">
              <?=csrf()?>
              <input type="hidden" name="id" value="<?=e($p['id'])?>">
              <input type="hidden" name="revision" value="<?=e($revision)?>">
              <button class="danger" type="submit" name="action" value="delete">Подтвердить удаление</button>
            </form>
          </details>
        </details>
        <?php endforeach;?>
      </div>
      <?php else:?>
      <div class="empty-state"><span aria-hidden="true">+</span><h3>Пока нет проектов</h3><p>Добавьте первую работу — она появится в портфолио сайта после публикации.</p></div>
      <?php endif;?>
    </section>
    <section id="new" class="admin-section">
      <div class="section-heading">
        <div><span class="eyebrow">РАЗДЕЛ 02 / НОВАЯ РАБОТА</span><h2>Добавить проект</h2></div>
      </div>
      <p class="section-note">Заполните основные данные, выберите изображение и категорию для карточки.</p>
      <form method="post" class="fields panel">
        <?=csrf()?>
        <input type="hidden" name="revision" value="<?=e($revision)?>">
        <?php fields(['name'=>'','subtitle'=>'','description'=>'','url'=>'','category'=>'apps','image'=>'project4.webp','order'=>100,'visible'=>true]);?>
        <div class="wide"><button type="submit" name="action" value="add">Добавить в портфолио <span aria-hidden="true">→</span></button></div>
      </form>
    </section>
    <?php endif;?>
    <section id="settings" class="admin-section">
      <div class="section-heading">
        <div><span class="eyebrow">РАЗДЕЛ 03 / ОФОРМЛЕНИЕ</span><h2>Настройки шаблона</h2></div>
        <a class="section-open-link" href="/" target="_blank" rel="noopener noreferrer">Открыть сайт <span aria-hidden="true">↗</span></a>
      </div>
      <p class="section-note">Управляйте текстами публичной страницы без изменения кода. Разделы ниже соответствуют блокам сайта; после сохранения обновите открытую страницу.</p>
      <?php if($canEditSettings):?>
      <form method="post" class="fields panel settings-panel">
        <?=csrf()?>
        <input type="hidden" name="action" value="save_settings">
        <input type="hidden" name="settings_revision" value="<?=e($settingsRevision)?>">
        <?php settingsFields($settings);?>
        <div class="wide actions"><button type="submit">Сохранить настройки <span aria-hidden="true">→</span></button><span class="save-hint">Изменения вступят в силу на сайте после обновления страницы.</span></div>
      </form>
      <?php else:?><p class="error" role="alert">Настройки недоступны до восстановления файла данных.</p><?php endif;?>
    </section>
    <section id="inquiries" class="admin-section">
      <div class="section-heading">
        <div><span class="eyebrow">РАЗДЕЛ 04 / СВЯЗЬ С КЛИЕНТАМИ</span><h2>Онлайн-обращения</h2></div>
        <span class="section-count"><strong><?=count($inquiries)?></strong> всего</span>
      </div>
      <p class="section-note">Здесь появляются заявки из формы на сайте. Просматривайте контакты, отмечайте обработанные обращения и удаляйте ненужные записи.</p>
      <?php if(!$canManageInquiries):?>
      <p class="error" role="alert">Не удалось прочитать обращения. Проверьте доступ к хранилищу.</p>
      <?php else:?>
      <div class="inquiry-summary" aria-label="Сводка обращений">
        <div><span>ВСЕГО</span><strong><?=count($inquiries)?></strong></div>
        <div><span>НОВЫЕ</span><strong><?= $inquiryUnreadCount ?></strong></div>
        <div><span>ПРОЧИТАНО</span><strong><?= $inquiryReadCount ?></strong></div>
      </div>
      <div class="inquiry-toolbar">
        <nav class="inquiry-filters" aria-label="Фильтр обращений">
          <a class="inquiry-filter <?=$inquiryFilter==='all'?'is-active':''?>" href="?status=all#inquiries" <?=$inquiryFilter==='all'?'aria-current="page"':''?>>Все <span><?=count($inquiries)?></span></a>
          <a class="inquiry-filter <?=$inquiryFilter==='unread'?'is-active':''?>" href="?status=unread#inquiries" <?=$inquiryFilter==='unread'?'aria-current="page"':''?>>Новые <span><?=$inquiryUnreadCount?></span></a>
          <a class="inquiry-filter <?=$inquiryFilter==='read'?'is-active':''?>" href="?status=read#inquiries" <?=$inquiryFilter==='read'?'aria-current="page"':''?>>Прочитанные <span><?=$inquiryReadCount?></span></a>
        </nav>
        <form method="get" action="/admin/" class="inquiry-search">
          <input type="hidden" name="status" value="<?=e($inquiryFilter)?>">
          <label class="visually-hidden" for="inquiry-search">Поиск по обращениям</label>
          <input id="inquiry-search" type="search" name="q" value="<?=e($inquirySearch)?>" placeholder="Имя, контакт или текст заявки" maxlength="240">
          <button type="submit">Найти</button>
          <?php if($inquirySearch!==''):?><a class="search-reset" href="?status=<?=e($inquiryFilter)?>#inquiries">Сбросить</a><?php endif;?>
        </form>
      </div>
      <?php if(!$inquiries):?>
      <div class="empty-state"><span aria-hidden="true">✉</span><h3>Пока обращений нет</h3><p>Заявки, отправленные через форму на сайте, автоматически появятся в этом разделе.</p></div>
      <?php elseif(!$visibleInquiries):?>
      <div class="empty-state"><span aria-hidden="true">⌕</span><h3>Ничего не найдено</h3><p>Измените поисковый запрос или выберите другой фильтр.</p><a class="section-open-link" href="?status=all#inquiries">Показать все обращения</a></div>
      <?php else:?>
      <div class="inquiry-list">
        <?php foreach(array_slice($visibleInquiries,0,100) as $inquiry):?>
        <article class="inquiry-card <?=$inquiry['read']?'is-read':'is-new'?>">
          <div class="inquiry-head">
            <div class="inquiry-person">
              <span class="inquiry-state"><span class="tag-dot" aria-hidden="true"></span><?=$inquiry['read']?'Прочитано':'Новое обращение'?></span>
              <h3><?=e($inquiry['name'])?></h3>
            </div>
            <time datetime="<?=e(gmdate(DATE_ATOM,$inquiry['created_at']))?>"><?=e(date('d.m.Y · H:i',$inquiry['created_at']))?></time>
          </div>
          <div class="inquiry-meta">
            <div><span>КОНТАКТ ДЛЯ ОТВЕТА</span><strong><?=e($inquiry['contact'])?></strong></div>
            <div><span>ИНТЕРЕСУЕТ УСЛУГА</span><strong><?=e($inquiry['service'])?></strong></div>
          </div>
          <?php if($inquiry['message']!==''):?><p class="inquiry-message"><?=e($inquiry['message'])?></p><?php endif;?>
          <div class="inquiry-actions">
            <form method="post">
              <?=csrf()?>
              <input type="hidden" name="id" value="<?=e($inquiry['id'])?>">
              <input type="hidden" name="inquiry_revision" value="<?=e($inquiryRevision)?>">
              <button class="secondary" type="submit" name="action" value="toggle_inquiry"><?=$inquiry['read']?'Вернуть в новые':'Отметить прочитанным'?></button>
            </form>
            <details class="inquiry-delete">
              <summary>Удалить</summary>
              <form method="post">
                <?=csrf()?>
                <input type="hidden" name="id" value="<?=e($inquiry['id'])?>">
                <input type="hidden" name="inquiry_revision" value="<?=e($inquiryRevision)?>">
                <button class="danger" type="submit" name="action" value="delete_inquiry">Подтвердить удаление</button>
              </form>
            </details>
          </div>
        </article>
        <?php endforeach;?>
      </div>
      <?php if(count($visibleInquiries)>100):?><p class="section-note">Показаны первые 100 из <?=count($visibleInquiries)?> подходящих обращений. Уточните поиск, чтобы найти остальные.</p><?php endif;?>
      <?php endif;?>
      <?php endif;?>
    </section>
  </main>
</div>
<?php endif;?>
</body>
</html>
