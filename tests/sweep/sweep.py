#!/usr/bin/env python3
"""Open every page as every kind of user, and follow every link on it.

Run it with tests/sweep/run.sh, which also makes the school it opens.
Usage: sweep.py http://127.0.0.1:8000 '{"admin": 1, "teacher": 2}' server.log

Fails when a page crashes, raises a PHP warning or hides an error, or when a
link leads to a page that is missing or forbidden for the person who was shown
it. Errors come from the server's log, because a page that breaks half-way has
already answered 200. Only sends GETs.
"""
import collections
import html
import http.client
import json
import os
import queue
import re
import sys
import threading
import urllib.parse as url

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
HOST = url.urlsplit(sys.argv[1]).netloc
PEOPLE = json.loads(sys.argv[2])
SERVER_LOG = sys.argv[3]
SKIP = re.compile(r'^/(logout|install|migrate|includes|scripts|tests|docs|sql|uploads|\.|assets|oauth|.*smoke_)')
LOGGED = re.compile(r'(?:PHP (?:Warning|Notice|Deprecated|Fatal error|Parse error)|Uncaught |Caught ).*')
# Links that change only one of these still open a different screen.
SCREENS = ('view', 'tab', 'op', 'type', 'status', 'mode', 'period')
PER_SCREEN = 2
WORKERS = 4


def fetch(cookies, method, path, body=None):
    conn = http.client.HTTPConnection(HOST, timeout=60)
    headers = {'Cookie': '; '.join(f'{k}={v}' for k, v in cookies.items())}
    if body is not None:
        headers['Content-Type'] = 'application/x-www-form-urlencoded'
    conn.request(method, path, body, headers)
    res = conn.getresponse()
    text = res.read().decode('utf-8', 'replace')
    for name, value in res.getheaders():
        if name.lower() == 'set-cookie':
            key, _, val = value.split(';')[0].partition('=')
            if val and val != 'deleted':
                cookies[key] = val
    return res.status, res.getheader('Location') or '', res.getheader('Content-Type') or '', text


def sign_in(user_id):
    cookies = {}
    page = fetch(cookies, 'GET', '/login.php')[3]
    token = re.search(r'LG_CSRF = "([^"]+)"', page).group(1)
    reply = fetch(cookies, 'POST', '/login.php', url.urlencode({'user_id': user_id, 'pin': '1234', '_csrf': token}))[3]
    if '"ok":true' not in reply:
        sys.exit(f'Could not sign in as user {user_id}: {reply[:200]}')
    return cookies


def every_page():
    for folder, dirs, files in os.walk(ROOT):
        dirs[:] = [d for d in dirs if not d.startswith('.')]
        for name in files:
            if name.endswith('.php'):
                yield '/' + os.path.relpath(os.path.join(folder, name), ROOT)


def sweep(person, user_id):
    cookies = sign_in(user_id)
    todo, lock = queue.Queue(), threading.Lock()
    done, per_screen, problems = set(), collections.Counter(), []

    def add(path, source):
        parts = url.urlsplit(path)
        if SKIP.match(parts.path):
            return
        screen = parts.path + '?' + ','.join(sorted(k + '=' + (v if k in SCREENS else '') for k, v in url.parse_qsl(parts.query)))
        with lock:
            if path in done or per_screen[screen] >= PER_SCREEN:
                return
            done.add(path)
            per_screen[screen] += 1
        todo.put((path, source))

    def open_page(path, source):
        status, location, kind, text = fetch(dict(cookies), 'GET', path)
        if status >= 500:
            problems.append(f'crash   {status} {path}' + (f'  (linked from {source})' if source else ''))
        elif source and status in (403, 404):
            problems.append(f'bad link {status} {path}  (linked from {source})')
        if location.startswith('/'):
            add(location, source)
        if 'html' not in kind:
            return
        links = re.findall(r'<a\b[^>]*?\bhref="([^"#]+)', text)
        for src in re.findall(r'<(?:img|iframe|video|audio|source)\b[^>]*?\ssrc="([^"]*)"', text):
            if src == '':
                problems.append(f'empty media source on {path}')
            links.append(src)
        for link in links:
            link = html.unescape(link)
            if link and not re.match(r'[a-z]+:|//', link, re.I):
                add(url.urljoin(path, link), path)

    def worker():
        while True:
            path, source = todo.get()
            try:
                open_page(path, source)
            except Exception as error:  # A dropped connection is a crash too.
                problems.append(f'crash   {path}: {error}')
            finally:
                todo.task_done()

    for page in every_page():
        add(page, '')
    for _ in range(WORKERS):
        threading.Thread(target=worker, daemon=True).start()
    todo.join()
    print(f'{person}: opened {len(done)} pages, {len(problems)} problems')
    return [f'{person}: {p}' for p in sorted(set(problems))]


found = [p for person, user_id in PEOPLE.items() for p in sweep(person, user_id)]
with open(SERVER_LOG, encoding='utf-8', errors='replace') as log:
    found += sorted({'php: ' + m.group(0) for m in map(LOGGED.search, log) if m})
print('\n'.join(found))
sys.exit(1 if found else 0)
