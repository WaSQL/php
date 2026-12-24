#!/usr/bin/env python3
"""dasql.py - run SQL on any database a WaSQL server can reach. It sends SQL and nothing else.

    python3 dasql.py mydb "select count(*) from orders"
    python3 dasql.py mydb select count(*) from orders
    python3 dasql.py path/to/mydb.sql                     (the whole file)
    echo "select 1" | python3 dasql.py mydb
    python3 dasql.py FILENAME DIRNAME QUERY               (how the editors call it)

The name picks the [section] of dasql.ini beside this program: "mydb" and "mydb.sql" both mean [mydb]. When there is
no such section, the directory name is tried. QUERY can be SQL, a shortcut name, or a file holding the SQL.
See README.md. Exit codes: 0 sent, 1 timeout or usage, 2 redirects, 3 HTTP, 4 connection or certificate.
"""
import configparser
import os
import sys

import requests
import urllib3

#the first word has to be one of these: SQL, or a command the WaSQL SQL prompt answers
WORDS = set("""select insert update delete with replace merge create alter drop truncate rename grant revoke comment
explain analyze describe desc show use set reset call execute exec do declare fetch copy load import export lock unlock
unload begin start commit rollback savepoint release end reindex pragma vacuum refresh checkpoint optimize
running running_queries fld fields idx indexes ddl tables views help commands history db versions grade cal sessions kill
uptime memory mem server processes df drives top os ps""".split())


def fail(message, code=1):
    print('DaSQL: ' + message)
    sys.exit(code)


def read_text(path):
    """The text of a file: UTF-8 with or without a BOM, else Windows-1252."""
    with open(path, 'rb') as handle:
        data = handle.read()
    try:
        return data.decode('utf-8-sig')
    except UnicodeDecodeError:
        return data.decode('cp1252', 'replace')


def first_word(text):
    """The first word of a query, skipping an opening parenthesis."""
    word = ''
    for char in text.lstrip(' (\t\r\n').lower():
        if not (char.isalnum() or char == '_'):
            break
        word += char
    return word


def skip_comments(text):
    """The text after any leading comments, only used to look at the first word."""
    while True:
        text = text.lstrip()
        if text.startswith(('--', '#')):
            text = text.partition('\n')[2]
        elif text.startswith('/*') and not text.startswith('/*!'):
            text = text.partition('*/')[2]
        else:
            return text


def stem(path):
    return os.path.splitext(os.path.basename(path.rstrip('/\\')))[0]


def parse(args):
    """Returns (name, dirname, query) from the arguments."""
    name, rest = args[0], args[1:]
    dirname = ''
    if rest and (rest[0] in ('', '.') or len(rest) > 1):
        #editors pass a directory second. A SQL word there after a plain section name starts the query instead.
        if os.path.splitext(name)[1] or first_word(rest[0]) not in WORDS:
            dirname = rest.pop(0)
    return name, dirname, ' '.join(rest).strip()


def load_query(name, query, params):
    """The SQL to run: from the arguments, a file, stdin, or the section's own query."""
    if query and os.path.isfile(query):
        path, query = query, read_text(query)
        if path.endswith('_deleteme'):
            os.remove(path)
    elif not query and os.path.isfile(name):
        query = read_text(name)
    if not query.strip() and sys.stdin is not None and not sys.stdin.isatty():
        query = sys.stdin.read()
    query = (query.strip() or params.get('query', '')).strip()
    #a query on a commented-out line still runs
    if '\n' not in query:
        for mark in ('--', '#'):
            if query.startswith(mark):
                return query[len(mark):].strip()
    return query


def auth(params):
    """The fields that sign in, for whichever of WaSQL's methods the section uses."""
    if params.get('apikey'):
        return {'apikey': params['apikey'], 'username': params.get('username', ''), '_auth': 1}
    if params.get('authkey'):
        return {'_auth': params['authkey']}
    if params.get('tauthkey'):
        return {'_tauth': params['tauthkey']}
    for field in ('username', 'email', 'phone'):
        if params.get(field):
            return {'_login': 1, field: params[field], 'password': params.get('password', '')}
    fail('dasql.ini has no authkey for this section')


def send(params, sql):
    """Posts the SQL to WaSQL's SQL prompt and returns the answer as text."""
    data = {
        'db': params.get('db', ''),
        'func': 'sql',
        'format': params.get('output_format', 'dos'),
        'offset': 0,
        'AjaxRequestUniqueId': 'dasql.py',
        '_menu': 'sqlprompt',
        #older WaSQL servers always un-double backslashes, newer ones only when told they are doubled
        'bs_escaped': 1,
        'sql_full': sql.replace('\\', '\\\\'),
    }
    data.update(auth(params))
    base = params.get('base_url', '').rstrip('/')
    if not base:
        fail('dasql.ini has no base_url for this section')
    verify = params.get('insecure', '').strip().lower() not in ('1', 'true', 'yes', 'on')
    if not verify:
        urllib3.disable_warnings(urllib3.exceptions.InsecureRequestWarning)
    try:
        answer = requests.post(base + '/php/admin.php', data, verify=verify)
    except requests.exceptions.SSLError:
        fail('the certificate of %s could not be verified, so nothing was sent. If you trust it, add insecure=1 to this '
             'section of dasql.ini' % base, 4)
    except requests.exceptions.Timeout:
        fail('Timeout error')
    except requests.exceptions.TooManyRedirects:
        fail('TooManyRedirects error', 2)
    except requests.exceptions.ConnectionError:
        fail('ConnectionError trying to connect to ' + base, 4)
    except requests.exceptions.RequestException as error:
        fail('Http Error: %s' % type(error).__name__, 3)
    #ISO-8859-1 never fails on an invalid byte
    return answer.content.decode('ISO-8859-1')


def main():
    if hasattr(sys.stdout, 'reconfigure'):
        sys.stdout.reconfigure(encoding='utf-8', errors='replace')
    args = sys.argv[1:]
    if not args or args[0] in ('-h', '--help'):
        print(__doc__)
        return 0 if args else 1
    ini = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'dasql.ini')
    if not os.path.isfile(ini):
        fail('dasql.ini not found. Copy dasql.ini.sample to dasql.ini and configure it.')
    config = configparser.ConfigParser(interpolation=None, strict=False)
    config.read_string(read_text(ini))

    name, dirname, query = parse(args)
    if os.path.splitext(name)[1].lower() not in ('', '.sql', '.txt') and not config.has_section(stem(name)) \
            and not config.has_section(stem(dirname)):
        fail('only SQL runs here, so %s was not run. Use a .sql file named for a dasql.ini section.' % os.path.basename(name))
    params = dict(config.items('global')) if config.has_section('global') else {}
    params.pop('query', None)
    section = next((s for s in (stem(name), stem(dirname)) if s and s != 'global' and config.has_section(s)), '')
    if section:
        params.update(config.items(section))
    elif not params.get('base_url'):
        fail('dasql.ini has no [%s] section' % stem(name))

    sql = load_query(name, query, params)
    for shortcut in ('%s:%s' % (section, sql), 'global:' + sql):
        if config.has_section(shortcut) and config.get(shortcut, 'query', fallback=''):
            sql = config.get(shortcut, 'query')
            break
    if not sql:
        fail('no SQL given')
    if first_word(skip_comments(sql)) not in WORDS:
        fail('that does not start with SQL, so it was not sent: ' + sql[:80])
    for line in send(params, sql).splitlines():
        if line.strip():
            print(line.strip())
    return 0


if __name__ == '__main__':
    sys.exit(main())
