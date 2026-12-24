#!/usr/bin/env python3
"""Give an MCP client the wamcp auth header, read from dasql/dasql.ini.

Set it as the "headersHelper" of the wamcp server in Claude Code, so the token is kept in one place:

    "headersHelper": "python /path/to/wasql/python/wamcp_headers.py"

Usage: wamcp_headers.py [section]
    section  dasql.ini section to take aikey from. Without it, a section whose base_url is on the same host as
             the MCP server is used: the one named for the host (such as [localhost]) if there is one.

Claude Code passes the server's URL in CLAUDE_CODE_MCP_SERVER_URL. A token is only printed for a section whose
base_url is on that host, so it is never sent to another server. The aikey is a read-only SQL key; the admin
authkey beside it is never used. See php/admin/wamcp.md.
"""
import configparser
import json
import os
import sys
from urllib.parse import urlsplit

LOCAL = ('localhost', '127.0.0.1', '::1')


def fail(message):
    """Print why no header can be given and stop. The token is never part of a message."""
    print('wamcp_headers: ' + message, file=sys.stderr)
    sys.exit(1)


def host_of(url):
    """Return the host and port of a URL, with the names for this computer treated as one."""
    url = url.strip().strip('"\'')
    parts = urlsplit(url if '//' in url else '//' + url)
    host = (parts.hostname or '').lower()
    return ('localhost' if host in LOCAL else host, parts.port)


def main():
    inifile = os.environ.get('DASQL_INI') or os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'dasql', 'dasql.ini')
    config = configparser.ConfigParser(interpolation=None, strict=False)
    try:
        if not config.read(inifile, encoding='utf-8-sig'):
            fail('not found: ' + os.path.normpath(inifile))
    except (configparser.Error, UnicodeError) as error:
        # the parser's own message can quote a line of the file, which may hold a secret
        fail('could not read dasql.ini (%s)' % type(error).__name__)

    server = os.environ.get('CLAUDE_CODE_MCP_SERVER_URL', '')
    target = host_of(server) if server else None

    if len(sys.argv) > 1:
        section = sys.argv[1]
        if not config.has_section(section):
            fail('dasql.ini has no [%s] section' % section)
    else:
        if not target:
            fail('name a dasql.ini section')
        matches = [s for s in config.sections()
                   if config.get(s, 'aikey', fallback='').strip() and config.get(s, 'base_url', fallback='')
                   and host_of(config.get(s, 'base_url')) == target]
        if not matches:
            fail('no dasql.ini section with an aikey has a base_url on %s' % target[0])
        # several connections can use the same server: take the section named for it, and never guess between tokens
        named = [s for s in matches if s.lower() == target[0]]
        if not named and len({config.get(s, 'aikey').strip() for s in matches}) > 1:
            fail('several sections on %s have different aikeys, so name one: %s' % (target[0], ', '.join(matches)))
        section = (named or matches)[0]

    token = config.get(section, 'aikey', fallback='').strip()
    if not token:
        fail('[%s] has no aikey' % section)
    if target and host_of(config.get(section, 'base_url', fallback='')) != target:
        fail('[%s] is for a different server than %s, so its token was not sent' % (section, target[0]))

    print(json.dumps({'WaSQL_aikey': token}))


if __name__ == '__main__':
    main()
