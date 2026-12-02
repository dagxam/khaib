import base64
import hashlib
import hmac
import html
import json
import os
import re
import secrets
import sys
import time
from collections import defaultdict, deque
from contextlib import asynccontextmanager
from pathlib import Path
from threading import Lock
from urllib.parse import urlsplit

import psycopg
from psycopg.rows import dict_row
from fastapi import FastAPI, Request
from fastapi.responses import HTMLResponse, RedirectResponse
from fastapi.staticfiles import StaticFiles

ROOT = Path(__file__).resolve().parent
KINDS = {"site": "Сайт", "app": "Приложение", "service": "Веб-сервис", "bot": "Бот", "other": "Другое"}
STATUSES = {"active": "В работе", "development": "Разработка", "paused": "Приостановлен", "archived": "Архив"}
COOKIE = "khaib_control_session"
TTL = 8 * 3600
attempts = defaultdict(deque)
lock = Lock()

def e(value):
    return html.escape(str(value or ""), quote=True)

def password_hash(password, salt=None):
    salt = salt or secrets.token_hex(16)
    digest = hashlib.scrypt(password.encode(), salt=bytes.fromhex(salt), n=16384, r=8, p=1).hex()
    return salt + ":" + digest

def verify_password(password, stored):
    try:
        if not 0 < len(password) <= 1024:
            return False
        salt, _ = stored.split(":", 1)
        return hmac.compare_digest(password_hash(password, salt), stored)
    except (ValueError, TypeError):
        return False

def key():
    secret = os.environ["CONTROL_SESSION_SECRET"]
    # A password rotation also invalidates all previously signed sessions.
    return hashlib.sha256((secret + ":" + os.environ["CONTROL_PASSWORD_HASH"]).encode()).digest()

def sign(payload):
    raw = base64.urlsafe_b64encode(json.dumps(payload, separators=(",", ":")).encode()).decode()
    return raw + "." + hmac.new(key(), raw.encode(), hashlib.sha256).hexdigest()

def read_session(token):
    try:
        if not token or len(token) > 2048:
            return None
        raw, signature = token.rsplit(".", 1)
        if not hmac.compare_digest(hmac.new(key(), raw.encode(), hashlib.sha256).hexdigest(), signature):
            return None
        data = json.loads(base64.urlsafe_b64decode(raw))
        if not isinstance(data, dict) or data["exp"] < time.time():
            return None
        return data
    except (ValueError, TypeError, KeyError):
        return None

def new_session(auth=False):
    return {"auth": auth, "csrf": secrets.token_urlsafe(32), "exp": int(time.time()) + (TTL if auth else 1800)}

def attach(response, session):
    response.set_cookie(COOKIE, sign(session), max_age=TTL if session["auth"] else 1800,
                        httponly=True, secure=os.getenv("CONTROL_COOKIE_SECURE", "1") != "0",
                        samesite="strict", path="/")
    return response

def get_session(request):
    return read_session(request.cookies.get(COOKIE))

def csrf_ok(session, form):
    return bool(session and hmac.compare_digest(str(form.get("csrf", "")), session["csrf"]))

def valid_url(value):
    if not value:
        return ""
    if len(value) > 500 or any(ord(c) < 33 for c in value):
        raise ValueError("Укажите корректный HTTPS- или HTTP-адрес.")
    try:
        parsed = urlsplit(value)
        if parsed.scheme not in ("http", "https") or not parsed.hostname or parsed.username or parsed.password:
            raise ValueError()
        _ = parsed.port
    except ValueError:
        raise ValueError("Укажите корректный HTTPS- или HTTP-адрес.")
    return value

def project_fields(form):
    name = str(form.get("name", "")).strip()
    kind = str(form.get("kind", ""))
    status = str(form.get("status", ""))
    repo = str(form.get("repo", "")).strip()
    notes = str(form.get("notes", "")).strip()
    if not 1 <= len(name) <= 120 or kind not in KINDS or status not in STATUSES or len(notes) > 2000:
        raise ValueError("Проверьте название, тип, статус и описание.")
    if repo and not re.fullmatch(r"[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+", repo):
        raise ValueError("Репозиторий укажите в формате owner/repo.")
    return (name, kind, status, valid_url(str(form.get("url", "")).strip()), repo, notes)

def db():
    return psycopg.connect(os.environ["DATABASE_URL"], row_factory=dict_row)

@asynccontextmanager
async def lifespan(app):
    if len(os.environ.get("CONTROL_SESSION_SECRET", "")) < 32 or not re.fullmatch(r"[0-9a-f]{32}:[0-9a-f]{128}", os.environ.get("CONTROL_PASSWORD_HASH", "")):
        raise RuntimeError("Configure CONTROL_SESSION_SECRET and CONTROL_PASSWORD_HASH before startup.")
    with db() as conn:
        conn.execute("""CREATE TABLE IF NOT EXISTS projects (
            id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            name VARCHAR(120) NOT NULL, kind VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL,
            url VARCHAR(500) NOT NULL DEFAULT '', repo VARCHAR(200) NOT NULL DEFAULT '',
            notes TEXT NOT NULL DEFAULT '', updated_at TIMESTAMPTZ NOT NULL DEFAULT now())""")
        conn.execute("""CREATE TABLE IF NOT EXISTS audit_log (
            id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, action TEXT NOT NULL,
            project_id BIGINT, detail TEXT NOT NULL, created_at TIMESTAMPTZ NOT NULL DEFAULT now())""")
    yield

app = FastAPI(title="KHAIB CONTROL", docs_url=None, redoc_url=None, openapi_url=None, lifespan=lifespan)
app.mount("/static", StaticFiles(directory=ROOT / "static"), name="static")

@app.middleware("http")
async def security_headers(request, call_next):
    response = await call_next(request)
    response.headers["Content-Security-Policy"] = "default-src 'self'; style-src 'self'; script-src 'none'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'"
    response.headers["X-Content-Type-Options"] = "nosniff"
    response.headers["X-Frame-Options"] = "DENY"
    response.headers["Referrer-Policy"] = "no-referrer"
    response.headers["Cache-Control"] = "no-store"
    response.headers["X-Robots-Tag"] = "noindex, nofollow"
    return response

def page(title, content, session=None, active=""):
    nav = ""
    if session and session["auth"]:
        nav = f"""<aside class="sidebar"><a class="brand" href="/"><span class="mark">KH</span><span>KHAIB<small>CONTROL CENTER</small></span></a>
        <p class="nav-label">УПРАВЛЕНИЕ</p><nav><a class="{'selected' if active=='home' else ''}" href="/">Обзор и проекты</a>
        <a class="{'selected' if active=='new' else ''}" href="/projects/new">Добавить проект</a><a class="{'selected' if active=='audit' else ''}" href="/audit">Журнал действий</a></nav>
        <p class="nav-label">ИНТЕГРАЦИИ · В РАЗРАБОТКЕ</p><nav class="disabled"><span>Мониторинг</span><span>Серверы и хостинг</span><span>GitHub и деплой</span><span>Резервные копии</span><span>Приложения и APK</span><span>Безопасность</span></nav>
        <div class="account"><strong>Администратор</strong><form method="post" action="/logout"><input type="hidden" name="csrf" value="{e(session['csrf'])}"><button class="quiet" type="submit">Выйти</button></form></div></aside>"""
    return HTMLResponse(f"""<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{e(title)} · KHAIB CONTROL</title><link rel="stylesheet" href="/static/style.css"></head><body class="{'workspace' if nav else 'login-page'}">{nav}<main id="main">{content}</main></body></html>""")

def error(message, status=400):
    response = page("Ошибка", f"<section class='panel'><h1>Ошибка</h1><p>{e(message)}</p><a class='button' href='/'>На главную</a></section>")
    response.status_code = status
    return response

def login_page(session, message=""):
    return page("Вход", f"""<section class="login panel"><div class="brand"><span class="mark">KH</span><span>KHAIB<small>CONTROL CENTER</small></span></div><p class="eyebrow">ЗАКРЫТАЯ ПАНЕЛЬ УПРАВЛЕНИЯ</p><h1>Добро пожаловать.</h1><p>Войдите в единый центр управления проектами.</p>{f'<p class="error">{e(message)}</p>' if message else ''}<form method="post" action="/login"><input type="hidden" name="csrf" value="{e(session['csrf'])}"><label>Пароль администратора<input type="password" name="password" required maxlength="1024" autocomplete="current-password"></label><button type="submit" class="button primary">Войти в панель →</button></form></section>""")

@app.get("/login")
def login(request: Request):
    session = get_session(request)
    if session and session["auth"]:
        return RedirectResponse("/", status_code=303)
    session = new_session()
    return attach(login_page(session), session)

@app.post("/login")
async def login_submit(request: Request):
    form = await request.form()
    session = get_session(request)
    if not csrf_ok(session, form):
        return error("Сессия формы истекла. Откройте страницу входа заново.", 403)
    ip = request.client.host if request.client else "unknown"
    now = time.monotonic()
    with lock:
        if len(attempts) > 10000:
            for address in list(attempts):
                if not attempts[address] or attempts[address][-1] < now - 900:
                    del attempts[address]
        if ip not in attempts and len(attempts) >= 10000:
            return error("Временно слишком много запросов.", 429)
        queue = attempts[ip]
        while queue and queue[0] < now - 900:
            queue.popleft()
        if len(queue) >= 5:
            return error("Слишком много попыток. Повторите через 15 минут.", 429)
        queue.append(now)
    if not verify_password(str(form.get("password", "")), os.environ["CONTROL_PASSWORD_HASH"]):
        response = login_page(session, "Неверный пароль.")
        response.status_code = 401
        return response
    with lock:
        attempts.pop(ip, None)
    with db() as conn:
        conn.execute("INSERT INTO audit_log(action, detail) VALUES (%s,%s)", ("Вход", "Авторизация администратора"))
    return attach(RedirectResponse("/", status_code=303), new_session(True))

@app.post("/logout")
async def logout(request: Request):
    if not csrf_ok(get_session(request), await request.form()):
        return error("Недействительная форма.", 403)
    response = RedirectResponse("/login", status_code=303)
    response.delete_cookie(COOKIE, path="/", secure=os.getenv("CONTROL_COOKIE_SECURE", "1") != "0", httponly=True, samesite="strict")
    return response

def logged(request):
    session = get_session(request)
    return session if session and session["auth"] else None

def redirect_login():
    return RedirectResponse("/login", status_code=303)

def project_link(url, label):
    try:
        url = valid_url(url)
    except ValueError:
        return ""
    return f'<a href="{e(url)}" target="_blank" rel="noopener noreferrer">{e(label)} ↗</a>' if url else ""

@app.get("/")
def dashboard(request: Request, q: str = "", kind: str = "", status: str = ""):
    session = logged(request)
    if not session:
        return redirect_login()
    with db() as conn:
        rows = conn.execute("SELECT * FROM projects ORDER BY updated_at DESC,id DESC").fetchall()
    counts = [("Всего проектов", len(rows)), ("В работе", sum(r["status"]=="active" for r in rows)), ("В разработке", sum(r["status"]=="development" for r in rows)), ("Приложения", sum(r["kind"]=="app" for r in rows))]
    cards = "".join(f'<div class="metric panel"><small>{e(label)}</small><strong>{number}</strong></div>' for label, number in counts)
    filtered = [r for r in rows if (not q or q.casefold() in (r["name"]+" "+r["url"]+" "+r["repo"]).casefold()) and (not kind or r["kind"]==kind) and (not status or r["status"]==status)]
    items = ""
    for r in filtered:
        repo_link = project_link("https://github.com/"+r["repo"], r["repo"]) if r["repo"] else ""
        items += f"""<article class="panel project"><div class="project-head"><span class="tag">{e(KINDS.get(r['kind'], r['kind']))}</span><span class="status {e(r['status'])}">{e(STATUSES.get(r['status'],r['status']))}</span></div><h2>{e(r['name'])}</h2><p class="links">{project_link(r['url'],r['url']) or 'Адрес не указан'}<br>{repo_link}</p><p>{e(r['notes'])}</p><a class="button" href="/projects/{r['id']}/edit">Управление →</a></article>"""
    if not items:
        items = '<div class="panel empty"><h2>Проекты не найдены</h2><p>Добавьте первый проект или измените параметры поиска.</p><a class="button" href="/projects/new">Добавить проект</a></div>'
    content = f"""<header class="top"><div><p class="eyebrow">ПАНЕЛЬ УПРАВЛЕНИЯ / 01</p><h1>Обзор проектов</h1><p>Ваши сайты, сервисы и приложения в одном месте.</p></div><a class="button primary" href="/projects/new">+ Новый проект</a></header><div class="metrics">{cards}</div><section><div class="section-head"><h2>Все проекты</h2><span>Найдено: {len(filtered)}</span></div><form class="filters" method="get"><input aria-label="Поиск" name="q" value="{e(q)}" placeholder="Название, домен, репозиторий"><select aria-label="Тип" name="kind">{options(KINDS,kind,'Все типы')}</select><select aria-label="Статус" name="status">{options(STATUSES,status,'Все статусы')}</select><button class="button" type="submit">Найти</button></form><div class="projects">{items}</div></section><div class="notice">Статусы задаются администратором. Автоматический мониторинг, GitHub-деплой и управление APK пока не подключены.</div>"""
    return page("Обзор", content, session, "home")

def options(values, selected, all_label=None):
    result = f'<option value="">{e(all_label)}</option>' if all_label else ""
    return result + "".join(f'<option value="{e(k)}" {"selected" if k==selected else ""}>{e(v)}</option>' for k,v in values.items())

def project_form(session, data=None, message=""):
    data = data or {}
    pid = data.get("id")
    action = f"/projects/{pid}/edit" if pid else "/projects/new"
    title = "Редактировать проект" if pid else "Новый проект"
    return page(title, f"""<header class="top"><div><p class="eyebrow">РЕЕСТР ПРОЕКТОВ</p><h1>{title}</h1><p>Сведения о проекте и ссылки на его ресурсы.</p></div><a class="button" href="/">← К проектам</a></header><section class="panel editor">{f'<p class="error">{e(message)}</p>' if message else ''}<form method="post" action="{action}"><input type="hidden" name="csrf" value="{e(session['csrf'])}"><label>Название<input name="name" required maxlength="120" value="{e(data.get('name'))}"></label><div class="two"><label>Тип проекта<select name="kind">{options(KINDS,data.get('kind','site'))}</select></label><label>Статус<select name="status">{options(STATUSES,data.get('status','development'))}</select></label></div><label>Адрес сайта<input name="url" type="url" maxlength="500" value="{e(data.get('url'))}" placeholder="https://example.ru"></label><label>GitHub-репозиторий<input name="repo" maxlength="200" value="{e(data.get('repo'))}" placeholder="owner/repo"></label><label>Описание и заметки<textarea name="notes" rows="5" maxlength="2000">{e(data.get('notes'))}</textarea></label><button class="button primary" type="submit">Сохранить проект</button></form><p class="muted">Не добавляйте пароли, токены или FTP-реквизиты в заметки.</p></section>""", session, "new" if not pid else "home")

@app.get("/projects/new")
def new_project(request: Request):
    session = logged(request)
    return project_form(session) if session else redirect_login()

@app.get("/projects/{pid}/edit")
def edit_project(request: Request, pid: int):
    session = logged(request)
    if not session:
        return redirect_login()
    with db() as conn:
        row = conn.execute("SELECT * FROM projects WHERE id=%s",(pid,)).fetchone()
    return project_form(session,row) if row else error("Проект не найден.",404)

async def save(request, pid=None):
    session = logged(request)
    if not session:
        return redirect_login()
    form = await request.form()
    if not csrf_ok(session, form):
        return error("Недействительная форма.",403)
    try:
        fields = project_fields(form)
        if len(fields[4]) > 200:
            raise ValueError("Слишком длинное имя репозитория.")
    except ValueError as exc:
        data = {k: str(form.get(k,"")) for k in ("name","kind","status","url","repo","notes")}
        data["id"] = pid
        response = project_form(session,data,str(exc))
        response.status_code = 400
        return response
    with db() as conn:
        if pid is None:
            row = conn.execute("INSERT INTO projects(name,kind,status,url,repo,notes) VALUES (%s,%s,%s,%s,%s,%s) RETURNING id",fields).fetchone()
            pid = row["id"]
            action = "Создание"
        else:
            row = conn.execute("UPDATE projects SET name=%s,kind=%s,status=%s,url=%s,repo=%s,notes=%s,updated_at=now() WHERE id=%s RETURNING id",(*fields,pid)).fetchone()
            if not row:
                return error("Проект не найден.",404)
            action = "Изменение"
        conn.execute("INSERT INTO audit_log(action,project_id,detail) VALUES (%s,%s,%s)",(action,pid,fields[0]))
    return RedirectResponse("/",status_code=303)

@app.post("/projects/new")
async def create_project(request: Request):
    return await save(request)

@app.post("/projects/{pid}/edit")
async def update_project(request: Request, pid: int):
    return await save(request,pid)

@app.get("/audit")
def audit(request: Request):
    session = logged(request)
    if not session:
        return redirect_login()
    with db() as conn:
        rows = conn.execute("SELECT * FROM audit_log ORDER BY id DESC LIMIT 100").fetchall()
    items = "".join(f"<tr><td>{e(r['created_at'].strftime('%d.%m.%Y %H:%M UTC'))}</td><td>{e(r['action'])}</td><td>{e(r['detail'])}</td></tr>" for r in rows)
    return page("Журнал",f'<header class="top"><div><p class="eyebrow">АУДИТ</p><h1>Журнал действий</h1><p>Последние 100 записей.</p></div></header><section class="panel table-wrap"><table><thead><tr><th>Время</th><th>Действие</th><th>Проект / описание</th></tr></thead><tbody>{items or "<tr><td colspan=3>Записей пока нет.</td></tr>"}</tbody></table></section>',session,"audit")

if __name__ == "__main__" and sys.argv[1:] == ["hash-password"]:
    import getpass
    password = getpass.getpass("New administrator password (16+ characters): ")
    if len(password) < 16:
        raise SystemExit("Password must contain at least 16 characters.")
    print(password_hash(password))
