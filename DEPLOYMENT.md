# Автообновление khaib.ru из GitHub

Исходники: **dagxam/khaib**, ветка **main**.
GitHub Actions: [Deploy khaib.ru (FTPS)](https://github.com/dagxam/khaib/actions/workflows/deploy.yml)

После настройки FTPS данные публикуются автоматически при каждом изменении ветки main. Деплой можно запустить вручную: Actions → Deploy khaib.ru (FTPS) → Run workflow.

## Обязательные настройки GitHub

Откройте репозиторий → **Settings → Secrets and variables → Actions**.

В разделе **Repository secrets** добавьте:

| Secret | Содержимое |
|---|---|
| `KHAIB_FTP_HOST` | FTPS-хост, предоставленный хостингом, например `ftp.example.org` |
| `KHAIB_FTP_USERNAME` | Имя FTPS-пользователя |
| `KHAIB_FTP_PASSWORD` | Пароль FTPS-пользователя |

В разделе **Repository variables** добавьте:

| Variable | Содержимое |
|---|---|
| `KHAIB_FTP_REMOTE_DIR` | **Проверенная** папка, из которой веб-сервер отдаёт `khaib.ru`. Пример (только если подтверждён вашим хостингом): `public_html/` или `/www/khaib.ru/`. Обязательно заканчивается на `/`. |
| `KHAIB_FTP_PORT` | Необязательно: порт явного FTPS (по умолчанию `21`) |

**Не добавляйте пароли в файлы репозитория, README или сообщения.**
Если у хостинга только SFTP (SSH, часто порт 22), этот workflow не подойдёт: нужно выбрать другой механизм деплоя.

## Защита данных и публикация

- Пока хотя бы один обязательный секрет или папка не задана, workflow завершается без отправки файлов на хостинг.
- Используется **FTPS (explicit TLS)**, не небезопасный plain FTP.
- Публикуются только HTML-файлы корня, каталог `assets/` и существующие файлы `robots.txt`, `sitemap.xml`, `favicon.ico`, `manifest.webmanifest`.
- `.github/`, история Git, README и секреты не отправляются.
- Массовое очищение каталога сервера запрещено (`dangerous-clean-slate: false`).
- Указывайте папку сайта `khaib.ru`, а не общий корень других сайтов; если неизвестно, узнайте путь у хостинга.
- До первого запуска проверьте наличие резервной копии текущего сайта, если на домене уже есть файлы.
- Если домен ещё не направлен на хостинг, настройте DNS и HTTPS в панели провайдера отдельно. GitHub Actions не меняет DNS.

## Проверка после настройки

1. Откройте [Actions](https://github.com/dagxam/khaib/actions/workflows/deploy.yml) и выберите «Run workflow».
2. Убедитесь, что шаг **Upload to khaib.ru by encrypted FTPS** действительно выполнен, а не пропущен.
3. Откройте `https://khaib.ru` и проверьте дизайн, изображения и мобильную версию.
4. Внесите небольшое изменение в `main`, дождитесь **зелёного статуса** workflow и проверьте изменение на сайте.

## Что осталось до полного подключения

Без **конкретных FTPS-реквизитов и реальной папки сайта** загрузка и проверка live-домена невозможны. В этой версии нет серверной обработки заявок, форма пока лишь копирует текст заявки.

## KHAIB CONTROL
The static landing remains index.html. The new PHP entry reads it unchanged while active. The fixed read-only control endpoint has no credentials; it is opted in via the owner-only khaib.ru pairing action in KHAIB CONTROL. The deployment verifies PHP first, then installs routing only when no existing .htaccess is found or the exact managed routing file already exists. If an unrelated .htaccess exists, the deploy refuses to change it; merge deploy/studio.htaccess manually after backup. Root and /index.html must both return X-KC-Studio-Guard: 1. This does not block public assets or other independently served paths. On API outage the last status is used for up to 15 minutes, then the studio fails open. Local rollback: remove the owned routing file (or only its rules if merged), restoring original DirectoryIndex. Never test real suspension without explicit authorization.

If cURL reports error 60, repair the complete certificate chain on the relevant HTTPS or FTPS endpoint. Do not disable certificate verification. The public site pairing is gated on both routed entry points returning the guard header over trusted HTTPS.
