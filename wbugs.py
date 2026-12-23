#!/usr/bin/env python3
"""wbugs.py - read and update the WaSQL bug list at https://bugs.wasql.us

  python wbugs.py list [words]                  bugs still to do; --status all|closed|fixed|..., --severity high, --component database.php
  python wbugs.py show 12                       one bug with its history
  python wbugs.py add "title" --symptom "..."   report a bug (--component --location --severity --cause --fix --workaround --notes)
  python wbugs.py edit 12 --cause "..."         change only the fields you give
  python wbugs.py fix 12 "how it was fixed"     mark it fixed
  python wbugs.py wontfix 12 "why"              close it without a fix
  python wbugs.py reopen 12
  python wbugs.py comment 12 "text"
  python wbugs.py stats | me
  python wbugs.py import [wasql_bugs.db]        copy the old SQLite file in, keeping the numbers. Safe to run again

Any text can be "-" to read it from standard input, or "@file" to read it from a file.
--json prints the raw answer. --dev uses dev-bugs.wasql.us.

The key comes from the WASQL_BUGS_KEY environment variable, else from LOCAL/bugs.apikey
(LOCAL/bugs-dev.apikey with --dev). Make one at https://bugs.wasql.us/account. Never commit it.

Exit codes: 0 worked, 1 the site said no or could not be reached, 2 wrong command line.
"""
import argparse, json, os, sys, time, urllib.error, urllib.parse, urllib.request
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime

HERE = os.path.dirname(os.path.abspath(__file__))
FIELDS = ('title', 'component', 'location', 'symptom', 'cause', 'fix', 'workaround', 'notes', 'resolution')
SEVERITIES = ('critical', 'high', 'medium', 'low', 'none')
STATUSES = ('new', 'open', 'working', 'fixed', 'wontfix', 'duplicate')
# the old file used letters at first: A silently wrong, B breaks in one setup, C and D surprising but works
OLD_SEVERITY = {'a': 'high', 'b': 'medium', 'c': 'low', 'd': 'low', '': 'none'}
OLD_STATUS = {'complete': 'fixed'}


class ApiError(Exception):
    """The site refused, or could not be reached. code is the http status, 0 when there was no answer."""
    def __init__(self, code, message):
        super().__init__(message)
        self.code = code


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """Never follow a redirect: it would carry the key to another address."""
    def redirect_request(self, *a, **k):
        return None


class Api:
    def __init__(self, base, key):
        self.base, self.key = base, key
        self.opener = urllib.request.build_opener(NoRedirect)

    def call(self, method, path, data=None):
        """Send one request and return the answer as a dict; raises ApiError when ok is not true."""
        body = None if data is None else json.dumps(data).encode()
        req = urllib.request.Request(f'{self.base}/api/{path}', data=body, method=method, headers={
            'X-Api-Key': self.key, 'Accept': 'application/json', 'User-Agent': 'wbugs',
            **({'Content-Type': 'application/json'} if body else {})})
        try:
            with self.opener.open(req, timeout=60) as r:
                code, raw = r.status, r.read()
        except urllib.error.HTTPError as e:
            code, raw = e.code, e.read()
        except (urllib.error.URLError, OSError) as e:
            raise ApiError(0, f'cannot reach {self.base}: {getattr(e, "reason", e)}')
        try:
            out = json.loads(raw)
        except ValueError:
            raise ApiError(code, f'{self.base} answered {code} without JSON')
        if not isinstance(out, dict) or not out.get('ok'):
            raise ApiError(code, out.get('error', 'unknown error') if isinstance(out, dict) else 'unknown answer')
        return out


def find_key(dev):
    key = os.environ.get('WASQL_BUGS_KEY', '').strip()
    path = os.path.join(HERE, 'LOCAL', 'bugs-dev.apikey' if dev else 'bugs.apikey')
    if not key and os.path.isfile(path):
        with open(path, encoding='utf-8-sig') as f:
            key = f.read().strip()
    if not key:
        sys.exit(f'No API key. Make one on the account page, then save it in {path} or set WASQL_BUGS_KEY.')
    return key


def text(v):
    """An argument, or what it points to."""
    if v == '-':
        return sys.stdin.read()
    if v and v.startswith('@') and os.path.isfile(v[1:]):
        with open(v[1:], encoding='utf-8-sig') as f:
            return f.read()
    return v


def show(b):
    print(f"#{b['num']} {b['title']}")
    print(f"{b['status']}, severity {b['severity']}, {'public' if b['is_public'] else 'private'}, opened {b['opened_at']}"
          + (f", closed {b['resolved_at']}" if b['resolved_at'] else '') + (f", duplicate of #{b['duplicate_of']}" if b['duplicate_of'] else ''))
    print(b['url'])
    for k in FIELDS[1:]:
        if (b.get(k) or '').strip():
            print(f'\n{k.upper()}\n{b[k]}')
    if b.get('history'):
        print('\nHISTORY')
        for h in b['history']:
            print(f"{h['at']} {h['by']}{' (' + h['via'] + ')' if h.get('via') else ''}: {h['kind']} {h['text']}".rstrip())


# ---------------------------------------------------------------- import
def old_date(s):
    """The old file has local times without a zone. Add this computer's zone so the server cannot misread them."""
    s = (s or '').strip()
    if len(s) == 10:
        s += ' 12:00:00'  # only a day is known; noon keeps it on that day in nearby time zones
    try:
        return datetime.strptime(s, '%Y-%m-%d %H:%M:%S').astimezone().isoformat()
    except ValueError:
        return ''


def old_bug(r):
    """One SQLite row as an API request."""
    sev, status = r['severity'].strip().lower(), r['status'].strip().lower()
    b = {k: r[k] for k in FIELDS}
    b.update(num=r['id'], severity=OLD_SEVERITY.get(sev, sev), status=OLD_STATUS.get(status, status), legacy_severity=r['severity'].strip(),
             legacy_ref=r['ref'].strip(), is_public=False, quiet=True)
    for new, old in (('opened_at', 'created_at'), ('changed_at', 'updated_at'), ('resolved_at', 'resolved_at')):
        d = old_date(r[old])
        if d:
            b[new] = d
    return b


def same(old, there):
    """Which fields differ between a row we would send and the bug on the site."""
    tidy = lambda k, v: ' '.join(str(v or '').split()) if k in ('title', 'component', 'location') else str(v or '').replace('\r', '').strip()
    out = [k for k in FIELDS + ('severity', 'status') if tidy(k, old[k]) != tidy(k, there.get(k))]
    return out + [k for k in ('opened_at', 'resolved_at') if (old.get(k) or '') != (there.get(k) or '')]


def do_import(api, path, dry):
    import sqlite3
    if not os.path.isfile(path):
        sys.exit(f'{path} does not exist')
    c = sqlite3.connect('file:' + urllib.parse.quote(os.path.abspath(path).replace('\\', '/')) + '?mode=ro', uri=True)
    c.row_factory = sqlite3.Row
    rows = [old_bug(r) for r in c.execute('SELECT * FROM bugs ORDER BY id')]
    c.close()
    bad = [f"#{b['num']}: {b['severity']}/{b['status']}" for b in rows if b['severity'] not in SEVERITIES or b['status'] not in STATUSES]
    if bad:
        sys.exit('These have a severity or status this script does not know. Nothing was sent:\n' + '\n'.join(bad))
    me = api.call('GET', 'me')
    if not (me['admin'] and me['can_write']):
        sys.exit('Import needs the key of an admin that can write. Nothing was sent.')
    print(f"{len(rows)} bugs in {path}, going to {api.base} as {me['name'] or me['username']}")
    if dry:
        for b in rows:
            print(f"#{b['num']:<4} {b['status']:<8} {b['severity']:<8} {b['title'][:90]}")
        print('Dry run: nothing was sent.')
        return 0

    def send(b):
        for wait in (1, 3, None):
            try:
                api.call('POST', 'bugs', b)
                return b, 'added', ''
            except ApiError as e:
                if e.code == 409:
                    return b, 'there', ''
                if wait is None or 400 <= e.code < 500:
                    return b, 'failed', str(e)
                time.sleep(wait)

    # each bug brings its own number, so a few can go at once
    with ThreadPoolExecutor(4) as pool:
        done = list(pool.map(send, rows))
    # do not trust the answers: read everything back and compare
    there, offset = {}, 0
    while True:
        page = api.call('GET', f'bugs?status=all&full=1&limit=200&offset={offset}')
        there.update((b['num'], b) for b in page['bugs'])
        offset += page['count']
        if not page['count'] or offset >= page['total']:
            break
    added = sum(1 for _, r, _ in done if r == 'added')
    already = sum(1 for _, r, _ in done if r == 'there')
    problems = [f"#{b['num']} failed: {why}" for b, r, why in done if r == 'failed']
    changed = []
    for b, r, _ in done:
        if r == 'failed':
            continue
        if b['num'] not in there:
            problems.append(f"#{b['num']} is missing on the site")
            continue
        diff = same(b, there[b['num']])
        if diff and r == 'added':
            problems.append(f"#{b['num']} arrived different: {', '.join(diff)}")
        elif diff:
            other = 'title' in diff
            (problems if other else changed).append(f"#{b['num']} " + (f"is a different bug on the site: {there[b['num']]['title'][:80]}" if other else f"was changed on the site since: {', '.join(diff)}"))
    print(f'{added} added, {already} already there, {len(problems)} problems. {len(there)} bugs on the site now.')
    for line in changed:
        print('  left alone: ' + line)
    for line in problems:
        print('  PROBLEM: ' + line)
    return 1 if problems else 0


# ---------------------------------------------------------------- command line
def main():
    for s in (sys.stdout, sys.stderr):
        s.reconfigure(encoding='utf-8', errors='replace')
    both = argparse.ArgumentParser(add_help=False)
    both.add_argument('--json', action='store_true', default=argparse.SUPPRESS)
    both.add_argument('--dev', action='store_true', default=argparse.SUPPRESS)
    ap = argparse.ArgumentParser(prog='wbugs.py', description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter, parents=[both])
    sub = ap.add_subparsers(dest='cmd', required=True, metavar='command')
    new = lambda name, **k: sub.add_parser(name, parents=[both], **k)
    p = new('list')
    p.add_argument('words', nargs='*')
    p.add_argument('--status', default='active', choices=('active', 'closed', 'all') + STATUSES)
    p.add_argument('--severity', choices=SEVERITIES)
    p.add_argument('--component')
    p.add_argument('--mine', action='store_true')
    p.add_argument('--full', action='store_true', help='with --json: include the long texts')
    p.add_argument('--limit', type=int, default=200)
    new('show').add_argument('num', type=int)
    for name in ('add', 'edit'):
        p = new(name)
        p.add_argument('title' if name == 'add' else 'num', **({} if name == 'add' else {'type': int}))
        for f in FIELDS:
            if not (name == 'add' and f == 'title'):
                p.add_argument('--' + f)
        p.add_argument('--severity', choices=SEVERITIES)
        p.add_argument('--status', choices=STATUSES)
        p.add_argument('--duplicate-of', type=int)
        p.add_argument('--public', choices=('yes', 'no'))
    for name in ('fix', 'wontfix', 'comment'):
        p = new(name)
        p.add_argument('num', type=int)
        p.add_argument('text')
    new('reopen').add_argument('num', type=int)
    new('stats')
    new('me')
    p = new('import')
    p.add_argument('file', nargs='?', default=os.path.join(HERE, 'wasql_bugs.db'))
    p.add_argument('--dry-run', action='store_true')
    a = ap.parse_args()
    dev = getattr(a, 'dev', False)
    api = Api('https://dev-bugs.wasql.us' if dev else 'https://bugs.wasql.us', find_key(dev))

    if a.cmd == 'import':
        return do_import(api, a.file, a.dry_run)
    if a.cmd == 'list':
        q = {'status': a.status, 'limit': a.limit, 'q': ' '.join(a.words), 'severity': a.severity, 'component': a.component, 'mine': 1 if a.mine else '', 'full': 1 if a.full else ''}
        out = api.call('GET', 'bugs?' + urllib.parse.urlencode({k: v for k, v in q.items() if v}))
    elif a.cmd == 'show':
        out = api.call('GET', f'bugs/{a.num}')
    elif a.cmd in ('add', 'edit'):
        data = {f: text(getattr(a, f)) for f in FIELDS if getattr(a, f, None) is not None}
        data.update({k: v for k, v in (('severity', a.severity), ('status', a.status), ('duplicate_of', a.duplicate_of)) if v is not None})
        if a.public:
            data['is_public'] = a.public == 'yes'
        if not data:
            ap.error('nothing to change')
        out = api.call('POST', 'bugs' if a.cmd == 'add' else f'bugs/{a.num}', data)
    elif a.cmd in ('fix', 'wontfix'):
        out = api.call('POST', f'bugs/{a.num}', {'status': 'fixed' if a.cmd == 'fix' else 'wontfix', 'resolution': text(a.text)})
    elif a.cmd == 'reopen':
        out = api.call('POST', f'bugs/{a.num}', {'status': 'open'})
    elif a.cmd == 'comment':
        out = api.call('POST', f'bugs/{a.num}/comments', {'comment': text(a.text)})
    else:
        out = api.call('GET', a.cmd)

    if getattr(a, 'json', False):
        print(json.dumps(out, indent=1, ensure_ascii=False))
    elif a.cmd == 'list':
        for b in out['bugs']:
            print(f"#{b['num']:<4} {b['status']:<9} {b['severity']:<8} {b['title']}" + (f"  [{b['component']}]" if b['component'] else ''))
        print(f"{out['count']} of {out['total']}")
    elif a.cmd == 'show':
        show(out['bug'])
    elif a.cmd in ('stats', 'me'):
        for k, v in out.items():
            if k != 'ok':
                print(f'{k}: ' + (', '.join(f'{x} {y}' for x, y in v.items()) if isinstance(v, dict) else str(v)))
    else:
        b = out['bug']
        print(f"#{b['num']} {b['status']}, {b['severity']}: {b['title']}\n{b['url']}")
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except ApiError as e:
        sys.exit(f'Error: {e}')
