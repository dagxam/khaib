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
COOKIE = "khaib_saas_session"
PLANS = {"starter": ("Старт", 5), "pro": ("Профи", 25), "studio": ("Студия", 100)}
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
    return hashlib.sha256(secret.encode()).digest()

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

def new_session(auth=False, user_id=None, sid=None):
    return {"auth": auth, "uid": user_id, "sid": sid, "csrf": secrets.token_urlsafe(32), "exp": int(time.time()) + (TTL if auth else 1800)}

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
    if len(os.environ.get("CONTROL_SESSION_SECRET", "")) < 32:
        raise RuntimeError("Configure CONTROL_SESSION_SECRET before startup.")
    with db() as conn:
        conn.execute("""CREATE TABLE IF NOT EXISTS control_accounts (
            id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            email VARCHAR(254) UNIQUE NOT NULL, password_hash TEXT NOT NULL,
            plan VARCHAR(20) NOT NULL CHECK (plan IN ('starter','pro','studio')),
            paid_until TIMESTAMPTZ NOT NULL, enabled BOOLEAN NOT NULL DEFAULT true)""")
        conn.execute("""CREATE TABLE IF NOT EXISTS control_sessions (
            token_hash CHAR(64) PRIMARY KEY, account_id BIGINT NOT NULL REFERENCES control_accounts(id) ON DELETE CASCADE,
            expires_at TIMESTAMPTZ NOT NULL)""")
        conn.execute("""CREATE TABLE IF NOT EXISTS tenant_projects (
            id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            account_id BIGINT NOT NULL REFERENCES control_accounts(id),
            name VARCHAR(120) NOT NULL, kind VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL,
            url VARCHAR(500) NOT NULL DEFAULT '', repo VARCHAR(200) NOT NULL DEFAULT '',
            notes TEXT NOT NULL DEFAULT '', updated_at TIMESTAMPTZ NOT NULL DEFAULT now())""")
        conn.execute("""CREATE TABLE IF NOT EXISTS tenant_audit (
            id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, account_id BIGINT NOT NULL REFERENCES control_accounts(id),
            action TEXT NOT NULL, project_id BIGINT, detail TEXT NOT NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT now())""")
        conn.execute("CREATE INDEX IF NOT EXISTS tenant_projects_account_idx ON tenant_projects(account_id)")
        conn.execute("CREATE INDEX IF NOT EXISTS tenant_audit_account_idx ON tenant_audit(account_id,id DESC)")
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
        <a class="{'selected' if active=='new' else ''}" href="/projects/new">Добавить проект</a><a class="{'selected' if active=='audit' else ''}" href="/audit">Журнал действий</a><a class="{'selected' if active=='plan' else ''}" href="/subscription">Подписка</a></nav>
        <p class="nav-label">ИНТЕГРАЦИИ · В РАЗРАБОТКЕ</p><nav class="disabled"><span>Мониторинг</span><span>Серверы и хостинг</span><span>GitHub и деплой</span><span>Резервные копии</span><span>Приложения и APK</span><span>Безопасность</span></nav>
        <div class="account"><strong>Мой аккаунт</strong><form method="post" action="/logout"><input type="hidden" name="csrf" value="{e(session['csrf'])}"><button class="quiet" type="submit">Выйти</button></form></div></aside>"""
    return HTMLResponse(f"""<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{e(title)} · KHAIB CONTROL</title><link rel="stylesheet" href="/static/style.css"></head><body class="{'workspace' if nav else 'login-page'}">{nav}<main id="main">{content}</main></body></html>""")

def error(message, status=400):
    response = page("Ошибка", f"<section class='panel'><h1>Ошибка</h1><p>{e(message)}</p><a class='button' href='/'>На главную</a></section>")
    response.status_code = status
    return response

def login_page(session, message=""):
    return page("Вход", f"""<section class="login panel"><div class="brand"><span class="mark">KH</span><span>KHAIB<small>CONTROL CENTER</small></span></div><p class="eyebrow">ЗАКРЫТАЯ ПАНЕЛЬ УПРАВЛЕНИЯ</p><h1>Добро пожаловать.</h1><p>Войдите в единый центр управления проектами.</p>{f'<p class="error">{e(message)}</p>' if message else ''}<form method="post" action="/login"><input type="hidden" name="csrf" value="{e(session['csrf'])}"><label>Email<input type="email" name="email" required maxlength="254" autocomplete="username"></label><label>Пароль<input type="password" name="password" required maxlength="1024" autocomplete="current-password"></label><button type="submit" class="button primary">Войти в панель →</button></form></section>""")

@app.get("/login")
def login(request: Request):
    session = get_session(request)
    if logged(request):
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
    email = str(form.get("email","")).strip().lower()
    with db() as conn:
        account = conn.execute("SELECT * FROM control_accounts WHERE email=%s AND enabled", (email,)).fetchone()
    # Perform scrypt even for unknown accounts to reduce user enumeration by timing.
    dummy = "0"*32 + ":" + "0"*128
    valid = verify_password(str(form.get("password","")), account["password_hash"] if account else dummy)
    if not account or not valid:
        response = login_page(session, "Неверный email или пароль.")
        response.status_code = 401
        return response
    with lock:
        attempts.pop(ip, None)
    sid = secrets.token_urlsafe(32)
    with db() as conn:
        conn.execute("DELETE FROM control_sessions WHERE expires_at <= now()")
        conn.execute("INSERT INTO control_sessions(token_hash,account_id,expires_at) VALUES (%s,%s,now()+interval '8 hours')", (hashlib.sha256(sid.encode()).hexdigest(),account["id"]))
        conn.execute("INSERT INTO tenant_audit(account_id,action,detail) VALUES (%s,%s,%s)", (account["id"],"Вход","Авторизация"))
    return attach(RedirectResponse("/", status_code=303), new_session(True,account["id"],sid))

@app.post("/logout")
async def logout(request: Request):
    if not csrf_ok(get_session(request), await request.form()):
        return error("Недействительная форма.", 403)
    session = logged(request)
    if session:
        with db() as conn:
            conn.execute("DELETE FROM control_sessions WHERE token_hash=%s AND account_id=%s",(hashlib.sha256(session["sid"].encode()).hexdigest(),session["uid"]))
    response = RedirectResponse("/login", status_code=303)
    response.delete_cookie(COOKIE, path="/", secure=os.getenv("CONTROL_COOKIE_SECURE", "1") != "0", httponly=True, samesite="strict")
    return response

def logged(request):
    session = get_session(request)
    if not session or not session.get("auth") or not isinstance(session.get("uid"),int) or not isinstance(session.get("sid"),str):
        return None
    with db() as conn:
        account = conn.execute("""SELECT a.id,a.email,a.plan,a.paid_until,(a.paid_until>now()) AS paid
            FROM control_accounts a JOIN control_sessions s ON s.account_id=a.id
            WHERE a.id=%s AND a.enabled AND s.token_hash=%s AND s.expires_at>now()""",
            (session["uid"],hashlib.sha256(session["sid"].encode()).hexdigest())).fetchone()
    if not account:
        return None
    session["account"] = account
    return session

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
        rows = conn.execute("SELECT * FROM tenant_projects WHERE account_id=%s ORDER BY updated_at DESC,id DESC",(session["uid"],)).fetchall()
    counts = [("Всего проектов", len(rows)), ("В работе", sum(r["status"]=="active" for r in rows)), ("В разработке", sum(r["status"]=="development" for r in rows)), ("Приложения", sum(r["kind"]=="app" for r in rows))]
    cards = "".join(f'<div class="metric panel"><small>{e(label)}</small><strong>{number}</strong></div>' for label, number in counts)
    filtered = [r for r in rows if (not q or q.casefold() in (r["name"]+" "+r["url"]+" "+r["repo"]).casefold()) and (not kind or r["kind"]==kind) and (not status or r["status"]==status)]
    items = ""
    for r in filtered:
        repo_link = project_link("https://github.com/"+r["repo"], r["repo"]) if r["repo"] else ""
        items += f"""<article class="panel project"><div class="project-head"><span class="tag">{e(KINDS.get(r['kind'], r['kind']))}</span><span class="status {e(r['status'])}">{e(STATUSES.get(r['status'],r['status']))}</span></div><h2>{e(r['name'])}</h2><p class="links">{project_link(r['url'],r['url']) or 'Адрес не указан'}<br>{repo_link}</p><p>{e(r['notes'])}</p><a class="button" href="/projects/{r['id']}/edit">Управление →</a></article>"""
    if not items:
        items = '<div class="panel empty"><h2>Проекты не найдены</h2><p>Добавьте первый проект или измените параметры поиска.</p><a class="button" href="/projects/new">Добавить проект</a></div>'
    content = f"""<header class="top"><div><p class="eyebrow">ПАНЕЛЬ УПРАВЛЕНИЯ / 01</p><h1>Обзор проектов</h1><p>Ваши сайты, сервисы и приложения в одном месте.</p></div><a class="button primary" href="/projects/new">+ Новый проект</a></header><div class="metrics">{cards}</div><section><div class="section-head"><h2>Все проекты</h2><span>Найдено: {len(filtered)}</span></div><form class="filters" method="get"><input aria-label="Поиск" name="q" value="{e(q)}" placeholder="Название, домен, репозиторий"><select aria-label="Тип" name="kind">{options(KINDS,kind,'Все типы')}</select><select aria-label="Статус" name="status">{options(STATUSES,status,'Все статусы')}</select><button class="button" type="submit">Найти</button></form><div class="projects">{items}</div></section><div class="notice">Статусы задаются владельцем аккаунта. Автоматический мониторинг, GitHub-деплой и управление APK пока не подключены.</div>"""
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
        row = conn.execute("SELECT * FROM tenant_projects WHERE id=%s AND account_id=%s",(pid,session["uid"])).fetchone()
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
        account = conn.execute("SELECT plan,(paid_until>now()) AS paid FROM control_accounts WHERE id=%s AND enabled FOR UPDATE",(session["uid"],)).fetchone()
        if not account or not account["paid"]:
            return error("Подписка истекла. Для изменения проектов необходимо продление.",403)
        if pid is None:
            count = conn.execute("SELECT count(*) AS n FROM tenant_projects WHERE account_id=%s",(session["uid"],)).fetchone()["n"]
            if count >= PLANS[account["plan"]][1]:
                return error("Достигнут лимит проектов по тарифу.",403)
            row = conn.execute("INSERT INTO tenant_projects(account_id,name,kind,status,url,repo,notes) VALUES (%s,%s,%s,%s,%s,%s,%s) RETURNING id",(session["uid"],*fields)).fetchone()
            pid = row["id"]
            action = "Создание"
        else:
            row = conn.execute("UPDATE tenant_projects SET name=%s,kind=%s,status=%s,url=%s,repo=%s,notes=%s,updated_at=now() WHERE id=%s AND account_id=%s RETURNING id",(*fields,pid,session["uid"])).fetchone()
            if not row:
                return error("Проект не найден.",404)
            action = "Изменение"
        conn.execute("INSERT INTO tenant_audit(account_id,action,project_id,detail) VALUES (%s,%s,%s,%s)",(session["uid"],action,pid,fields[0]))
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
        rows = conn.execute("SELECT * FROM tenant_audit WHERE account_id=%s ORDER BY id DESC LIMIT 100",(session["uid"],)).fetchall()
    items = "".join(f"<tr><td>{e(r['created_at'].strftime('%d.%m.%Y %H:%M UTC'))}</td><td>{e(r['action'])}</td><td>{e(r['detail'])}</td></tr>" for r in rows)
    return page("Журнал",f'<header class="top"><div><p class="eyebrow">АУДИТ</p><h1>Журнал действий</h1><p>Последние 100 записей.</p></div></header><section class="panel table-wrap"><table><thead><tr><th>Время</th><th>Действие</th><th>Проект / описание</th></tr></thead><tbody>{items or "<tr><td colspan=3>Записей пока нет.</td></tr>"}</tbody></table></section>',session,"audit")

@app.get("/subscription")
def subscription(request: Request):
    session = logged(request)
    if not session:
        return redirect_login()
    account = session["account"]
    name, limit = PLANS[account["plan"]]
    with db() as conn:
        count = conn.execute("SELECT count(*) AS n FROM tenant_projects WHERE account_id=%s",(session["uid"],)).fetchone()["n"]
    state = "Активна" if account["paid"] else "Истекла — только просмотр"
    return page("Подписка", f"""<header class="top"><div><p class="eyebrow">МОЙ АККАУНТ</p><h1>Подписка</h1><p>{e(account['email'])}</p></div></header><section class="panel"><h2>{e(name)}</h2><p>{e(state)}</p><p>Проекты: {count} из {limit}</p><p>Действует до: {e(account['paid_until'].isoformat())}</p><p>Продление пока оформляется через владельца сервиса. Онлайн-оплата не подключена.</p></section>""",session,"plan")

if __name__ == "__main__":
    import argparse
    import getpass
    parser = argparse.ArgumentParser(description="KHAIB CONTROL account administration")
    sub = parser.add_subparsers(dest="command",required=True)
    for command in ("create-account","renew-account"):
        p = sub.add_parser(command)
        p.add_argument("email")
        p.add_argument("--plan",choices=PLANS,required=True)
        p.add_argument("--days",type=int,required=True)
    args = parser.parse_args()
    email = args.email.strip().lower()
    if not re.fullmatch(r"[^\s@]+@[^\s@]+\.[^\s@]+",email) or len(email)>254 or not 1<=args.days<=3660:
        parser.error("Invalid email or subscription duration")
    with db() as conn:
        if args.command=="create-account":
            password = getpass.getpass("New password (16+ characters): ")
            if not 16<=len(password)<=1024 or password != getpass.getpass("Repeat password: "):
                parser.error("Invalid or mismatched password")
            conn.execute("INSERT INTO control_accounts(email,password_hash,plan,paid_until) VALUES (%s,%s,%s,now()+(%s * interval '1 day'))",(email,password_hash(password),args.plan,args.days))
        else:
            result = conn.execute("UPDATE control_accounts SET plan=%s,paid_until=GREATEST(paid_until,now())+(%s * interval '1 day') WHERE email=%s",(args.plan,args.days,email))
            if not result.rowcount:
                parser.error("Account not found")
    print("Account saved.")
