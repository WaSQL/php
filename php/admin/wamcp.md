# WaMCP — WaSQL Model Context Protocol Server

WaMCP exposes your WaSQL databases as MCP tools so AI assistants (Claude, Cursor, Windsurf, etc.) can query and inspect them directly during a conversation.

---

## How It Works

WaMCP is a PHP page (`wamcp`) that speaks the [MCP JSON-RPC 2.0 protocol](https://modelcontextprotocol.io) over HTTP. When an AI tool calls one of the WaMCP tools, it sends a POST request to your WaSQL instance. It signs in with a **read-only SQL key** (`aikey`) in the `WaSQL_aikey` header. Admin tokens are not accepted.

### Available Tools

| Tool | Parameters | Description |
|---|---|---|
| `help` | | List all available tools with descriptions |
| `databases` | `[dbtype] [filter]` | List WaMCP-enabled databases, one compact line per type, optionally filtered by type (mysql, postgresql, mssql, etc.) and/or a substring filter on id/name |
| `getdb` | `[db_id]` | Show connection info for a database |
| `getuser` | | Show info about the authenticated user |
| `tables` | `[db_id] [filter]` | List tables, optionally filtered by name substring |
| `fields` | `{tablename} [db_id] [filter]` | List columns for a table, optionally filtered by name substring |
| `ddl` | `{tablename} [db_id]` | Show the `CREATE TABLE` statement for a table |
| `indexes` | `{tablename} [db_id] [filter]` | Show indexes on a table, optionally filtered by column name |
| `query` | `{sql} [db_id] [maxrows] [maxchars] [maxcell] [all] [timeout]` | Execute a read-only SQL query (SELECT, SHOW, EXPLAIN, DESCRIBE, WITH). Output is capped by default (50 rows, 4000 chars, 2000 chars/cell) to control token usage — a single row/column result returns the raw value, not a table. Raise the caps, or pass `all:true`, for the full result. Every result reports elapsed time, and a failed query returns the driver error (not "No rows"). `timeout` (seconds, default 120 — or the database's `wamcp_timeout` attribute / config `wamcp_query_timeout`) is enforced **on the database** for Postgres and MySQL/MariaDB, so a query you gave up on does not keep running |
| `schema` | `[db_id] [filter] [detail] [maxtables] [all]` | Compact schema overview — `"table: col, col, …"` (or `"col type, …"` with `detail:true`) for every table matching an optional filter. Cheaper than hand-written `information_schema`/`pg_catalog`/`DESCRIBE` queries for a broad look at table shapes. Capped at 30 tables by default |
| `pagesrc` | `{page} {field} [db_id] [grep] [lines] [maxchars] [all]` | Fetch one field (`name`, `body`, `functions`, `controller`, `js`, `css`, `meta`) of a single `_pages` record by id or name. Use `grep` or `lines` to pull just a section — far cheaper than `SELECT field FROM _pages` via `query` for large pages |
| `website_grade` | `{url} [maxpages]` | Crawl a live website and run the SEO / AEO / GEO grader — the same engine as the Website Checker admin page's "Fix with AI" tab. Returns the overall grade plus every failed check (SEO, Open Graph/Twitter, AEO/GEO, Misc) with the affected page, example element, and suggested fix. Grades any public URL, not a WaSQL database — does not take/require `db_id` |

All tools except `databases`, `help`, `getuser`, and `website_grade` **require** a `db_id` argument — declared as a required property in each tool's `inputSchema`, so a compliant MCP client should refuse to call the tool without it. Call `databases` once to look up ids, then pass `db_id` on every subsequent call.

### Database Targeting

WaMCP has no server-side "active database" and no silent default — every call is self-contained. `db_id` is resolved in this order:
1. `db_id` argument passed directly to the tool call — the only supported way for `tools/call`
2. `db_id` path segment in the MCP URL (e.g. `?_menu=wamcp/mydb`) — used only as the fallback for MCP methods that don't carry a `db_id` argument at all

If neither resolves a database, the tool returns an error (`db_id is required...`) instead of guessing. There used to be a `setdb` tool that saved a per-user default to `_users.wamcp`, and a fallback to "the first WaMCP-enabled database" — both were removed: the saved default was keyed only by `_users._id`, not by connection, so two agents sharing one `WaSQL_aikey` token running at the same time could silently overwrite each other's selected database, and the "first database" fallback meant an omitted `db_id` would silently query the wrong database instead of failing. Requiring `db_id` on every call has no shared state to clobber and no wrong guess to make. The server also sends this guidance as `instructions` in its MCP `initialize` response so compliant clients surface it automatically.

---

## Enabling / Disabling Databases

Databases on this server are available through `config.xml`, and other WaSQL servers through `dasql/dasql.ini`: a section there needs `base_url`, `wamcp=true` and the `aikey` copied from **that server's** DaSQL page. Without an `aikey` the section is refused; the admin `authkey` is never used. The other server needs `php/aisql.php` (December 2026 or later).

All databases in your WaSQL server config are available to WaMCP by default. To **exclude** a database, set `wamcp=false` in its config block:

```xml
<database
    name="internal_db"
    dbtype="mysqli"
    dbhost="localhost"
    dbname="internal_db"
    dbuser="myuser"
    dbpass="mypassword"
    wamcp="false" />
```

You can also set `wamcp` to a friendly display name — that name will appear in the `databases` tool output:

```xml
<database
    name="mydb"
    dbtype="mysqli"
    dbhost="localhost"
    dbname="mydb"
    dbuser="myuser"
    dbpass="mypassword"
    wamcp="My Database" />
```

The key has to belong to an active **WaSQL admin**.

---

## Finding your read-only key

Open the **DaSQL** page in the WaSQL admin menu and copy the `aikey` line. The key works only in WaMCP and `php/aisql.php`. It cannot sign in to the site or the backend, and it cannot change data.

**The token is tied to one user in one database.** It is a JWT signed with that install's secret (`php/usertoken.php`); it carries the `_users._id`, a hash of the database name and a value derived from the username and password, and never the password itself. It stops working when the username or password changes, when the signing secret changes (`auth_secret` in `config.xml`, or the `_authkey` table), or when it is used against a different database. Copy a new one from the DaSQL page of the install you are pointing at.

---

## Troubleshooting

**MCP client reports a schema/validation error instead of an auth error** — e.g. Claude Code showing
`invalid_union ... Invalid input: expected "2.0"` and `expected number, received undefined` for `id`:

That is the client failing to parse the response body, not a protocol bug. Reproduce it outside the client:

```bash
curl -s -X POST "http://your-host/php/admin.php?_menu=wamcp" \
  -H "Content-Type: application/json" \
  -H "WaSQL_aikey: YOUR_TOKEN" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'
```

- A JSON-RPC `error` object naming authentication → the token is stale/wrong for this install (see "Finding your read-only key" above). Regenerate it and update the client config.
- Anything that is not JSON-RPC (HTML, a PHP warning, a `{"success":false,...}` body) → something upstream of the controller printed output; fix that first, since every MCP call will fail schema validation.

Auth failures on a JSON-RPC POST intentionally answer **HTTP 200 with a JSON-RPC error** (code `-32001`), not `401` — a `401` makes MCP clients start an OAuth discovery flow that WaMCP does not implement, which buries the real cause.

**`db_id is required`** (tool result with `isError:true`) — the tool call omitted `db_id` and no `db_id` URL path segment was set either. Call `databases` to list valid ids and pass one explicitly; see "Database Targeting" above.

**`Database '{id}' not found or is excluded from WaMCP`** — `db_id` doesn't match any `config.xml` database section (or dasql.ini section), or it matches one carrying `wamcp="false"`. Call `databases` to confirm the exact id.

---

## Setup: Claude Code (CLI)

Claude Code reads MCP servers from `C:\Users\<you>\.claude.json` (Windows) or `~/.claude.json` (Mac/Linux). Add a `mcpServers` entry at the root of that file:

```json
{
  "mcpServers": {
    "wamcp": {
      "type": "http",
      "url": "http://your-wasql-host/php/admin.php?_menu=wamcp",
      "headers": {
        "WaSQL_aikey": "YOUR_AIKEY_HERE"
      }
    }
  }
}
```

To target a specific database by default, append its `db_id` to the URL:

```
"url": "http://your-wasql-host/php/admin.php?_menu=wamcp/mydb"
```

After saving, restart Claude Code. The `wamcp` tools will appear automatically.

### Keeping the token in `dasql.ini` instead (recommended)

A token pasted into `.claude.json` is a second copy to update whenever it changes. Claude Code can instead run `python/wamcp_headers.py` each time it connects, which reads `aikey` from `dasql/dasql.ini`.

1. Give `dasql.ini` a section for the server wamcp runs on:

```ini
[localhost]
base_url=http://localhost
aikey=YOUR_AIKEY_HERE
```

2. Use `headersHelper` in place of `headers`, with the full path to your WaSQL folder (`python3` on Linux and macOS):

```json
"wamcp": {
  "type": "http",
  "url": "http://localhost/php/admin.php?_menu=wamcp",
  "headersHelper": "python /path/to/wasql/python/wamcp_headers.py"
}
```

Or add it from a shell:

```bash
claude mcp remove wamcp -s user
claude mcp add-json -s user wamcp '{"type":"http","url":"http://localhost/php/admin.php?_menu=wamcp","headersHelper":"python /path/to/wasql/python/wamcp_headers.py"}'
```

The script uses a section whose `base_url` is on the same host as `url`, preferring the one named for the host (`[localhost]`). If several have different tokens and none is named that way, add a section name after the script path. It never sends a token to another host. After changing the token, reconnect from `/mcp` or restart: wamcp answers a bad token with HTTP 200, so Claude Code does not retry by itself.

---

## Setup: Cursor / Windsurf / Zed / Continue

These editors support MCP via a config file — typically `.cursor/mcp.json`, `.windsurf/mcp.json`, or the editor's settings UI. Use the same HTTP transport format:

```json
{
  "mcpServers": {
    "wamcp": {
      "type": "http",
      "url": "http://your-wasql-host/php/admin.php?_menu=wamcp",
      "headers": {
        "WaSQL_aikey": "YOUR_AIKEY_HERE"
      }
    }
  }
}
```

Refer to your editor's MCP documentation for the exact config file location.

---

## Setup: ChatGPT

Add WaMCP as a remote MCP server in ChatGPT Settings → Connectors → Add MCP Server. Use the same HTTP endpoint and pass the `WaSQL_aikey` token as a custom header.

---

## Setup: Other LLMs / Generic MCP Clients

Any MCP client that supports **HTTP Streamable transport** (MCP protocol version `2024-11-05`) can connect:

- **Endpoint:** `POST http://your-wasql-host/php/admin.php?_menu=wamcp`
- **Protocol:** JSON-RPC 2.0, MCP `2024-11-05`
- **Auth header:** `WaSQL_aikey: YOUR_AIKEY`
- **Content-Type:** `application/json`

The server responds to `initialize`, `tools/list`, and `tools/call` in standard MCP format.

---

## Security Notes

- **Read-only is enforced on the server** (`php/extras/aisql.php`), for every tool. A query must be one `SELECT`, `WITH`, `EXPLAIN SELECT`, `SHOW` or `DESCRIBE`. On MySQL/MariaDB and Postgres it also runs in a read-only transaction, so the database refuses a write even if the check missed it.
- **Other engines** (SQL Server, Oracle, HANA, SQLite, c-tree, Snowflake, DuckDB) have the check only. Give those connections a database login that cannot write.
- **An AI that can edit pages can still change data**, because pages are code. Keep that work on a dev site.
- All databases are exposed by default; set `wamcp="false"` on any database you want to hide from WaMCP.
- For production, run WaSQL behind HTTPS so the auth token is not transmitted in plaintext.
- Each user has their own token. It does not expire. Revoke it by **changing that user's password**, disabling the account (`active=0`) or removing the `_users` record. To cancel everyone's tokens, change `auth_secret` or delete the row in `_authkey`.
