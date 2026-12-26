# WaSQL Reference (deep detail — read on demand)

This is the companion to `CLAUDE.md`. `CLAUDE.md` holds the always-relevant rules and gotchas; **this file holds the deep, feature-specific detail** you pull in only when the task touches that feature. All of it is verified against ~100 production WaSQL sites in `postedit/postEditFiles`.

**Read the section that matches your task:**

| If you are… | Read |
|---|---|
| Building a list grid / passing query options | [Data access — options & grids](#data-access--options--grids) |
| Querying a second DB (postgres/hana/mssql/c-tree) | [Named / secondary DB connections](#named--secondary-db-connections) |
| Working with views / templates / getView | [Views & templates (deep)](#views--templates-deep) |
| Building or saving a form | [Form building](#form-building) · [How addEditDBForm saves](#how-addeditdbform-saves--the-save-is-global) |
| Making a section reload via AJAX | [Section-refresh pattern](#section-refresh-pattern) |
| Stopping a refresh from blanking the section it reloads | [Kill the refresh flicker: `setprocessing`](#kill-the-refresh-flicker-point-setprocessing-at-the-button-not-the-section) |
| Making a value/row open a detail modal (no form) | [Read-only detail popup (centerpop)](#read-only-detail-popup-centerpop) |
| Building a "manage {things}" admin tab | [CRUD-tab pattern](#crud-tab-pattern) |
| Adding a chart | [Chart.js extra](#chartjs-the-chartjs-extra) |
| Building a server/DB health or monitoring page | [Server / system health in PHP](#server--system-health-in-php) |
| Writing DB record hooks / crons / query consoles | [_triggers](#_triggers--db-record-lifecycle-hooks) · [cron_*](#cron_-pages) · [_prompts](#_prompts--saved-querycode-console-not-ai-prompts) |
| Resizing/converting/compressing an uploaded image | [File upload processing](#file-upload-processing-resize--convert--maxkb--reencode) |
| Documenting functions | [PHPDoc / JSDoc convention](#phpdoc--jsdoc-convention) |
| Want copy-paste starters | [Common scenarios](#common-scenarios-copy-paste-starters) |
| Building a REST/JSON-RPC/MCP endpoint page | [Machine-facing pages](#machine-facing-pages-rest--json-rpc--mcp-endpoints) |
| Reading a remote host's OS/DB health, or SFTPing a file | [Server / system health](#server--system-health-in-php) · [SFTP](#sftp--which-extra-to-use-verified-2026-08) |
| Backing up/restoring a database | [Database backup & restore](#database-backup--restore-dumpdb--shdb_importsh) |
| A table/column that reads back empty for no reason | [Reserved word as a column name](#a-reserved-word-as-a-column-name-makes-a-table-unreadable-verified-2026-08-18) |
| A page's own css/js not applying where expected | [Page css/js are page-scoped](#a-pages-cssjs-are-page-scoped--shared-styles-belong-in-the-template) |
| Calling an external JSON REST API from PHP | [Calling a JSON REST API](#calling-a-json-rest-api--use-postjson-its-limit-is-post-only-verified-2026-08-18) |
| Building/finishing a new site — SEO, AEO & GEO baseline | [SEO, AEO & GEO baseline](#seo-aeo--geo-baseline-for-every-new-site) |

---

## Data access — options & grids

### `-` option keys for data access
- `-table` — table name. `-fields` — comma list of columns to SELECT. `-where` — raw SQL WHERE fragment.
- `-order` — ORDER BY (supports `desc`). `-limit` / `-start` — paging.
- `-index` — re-key the returned array by a column (e.g. `'-index'=>'username'`).
- `-query` — supply full raw SQL, bypassing the `-table`/`-where` builder.
- `-relate` — array `fk_column => related_table`; auto-expands foreign keys into the result.
- `-upsert` / `-upserton` — comma list of columns; turns add/edit into an upsert keyed on them.
- `-skiperrors` (**`addDBRecords`/`dbAddRecords` bulk insert only**) — import the good rows and skip the bad ones instead of rejecting the whole batch. Covers **both** failure modes: (a) a row missing a required (`NOT NULL`, no-default) column is dropped before the insert; (b) if the bulk `INSERT` itself then fails (duplicate unique key, FK violation, strict-mode value error — all-or-nothing), the batch is automatically retried **row-by-row** via `mysqlAddDBRecordsRowByRow`, inserting every row that works. Every skipped row lands in the global `$mysqlAddDBRecordsResults['skipped']` (`message`, `rec`), the real insert count in `$mysqlAddDBRecordsResults['inserted']`. `['skipped']` is populated **even without the flag** for case (a), so a failed import can still report which row/field aborted it. The Admin ▸ Import CSV form exposes this as a "Skip error rows" checkbox.
- **`delDBRecord` is the one exception to dashless-key filtering:** `delDBRecord(['-table'=>'x','_id'=>5])` deletes nothing and returns an error STRING (page code usually discards it, so it looks like the Delete button "did nothing"). Always pass `-where`: `delDBRecord(['-table'=>'x','-where'=>"_id={$id} AND owner_id={$owner_id}"])` — cast/escape interpolated values — and check the return value (core bug #51, documented rather than changed so a delete can never widen its match).
- `-nocache` — bypass the query cache (use in crons and after writes).
- `-debug` — dump the generated SQL.
- `-results_eval` / `-results_eval_params` — callback run over the result set to compute extra columns.

### `databaseListRecords` — HTML data grid
(Formerly `listDBRecords` — that alias still works but is being replaced; write `databaseListRecords`.) Two modes: `['-list'=>$prefetchedRecs]`, or query mode with `-table`. Presentation keys: `-listfields` (columns to show), `-action`, `-tableclass`, `-tableheight`, `-hidesearch`, `-searchfields`, `-sorting`, `-export`. Per-column overrides use a dashless `fieldname_options` array with HTML attrs and `%_id%` token substitution. **Keep the (often lengthy) option array in a `functions` helper, not inline in the controller:**
```php
// in the page's functions field (the "model"):
function pageScriptsGrid(){
  return databaseListRecords(['-table'=>'modq_scripts','-listfields'=>'_id,name,_cdate',
    'name_options'=>['data-nav'=>'/t/1/modq/scripts/addedit/%_id%']]);
}
// controller just calls it:
$grid = pageScriptsGrid();
```

**⚠ A `{field}_eval` that queries per row is an N+1.** Each grid row runs `{field}_eval` once (`return renderCell('%_id%');`), so a helper that does its own `getDBRecord`/`dbGetRecord` inside fires once per visible row — 50 rows ≈ 50+ extra queries, which reads as "this grid is slow" even on a tiny table (it is *not* a missing-index problem). Fix: add `-results_eval => 'gridPrime'`, have `gridPrime($recs)` stash whatever the cells need (e.g. a decoded JSON column) into a request-level cache keyed by `_id` **and return `$recs` unchanged**, then have the `_eval` helper read the cache. `-results_eval` runs once, before any row renders. The grid's `SELECT` has no `-fields` restriction by default, so a JSON/blob column the cells need is already in each `$rec`.

**Quick-filter operators are two-letter codes, and client vs. server disagree.** `-quickfilters` / `wacss.pagingAddFilters(frm,"field oper value")` store `field-oper-value` in the chip; `databaseParseFilters` (server) understands `ct nct ca nca eq neq ea nea gt lt egt elt ib nb db` — note **`egt`/`elt`** for `>=`/`<=`, there is no `ge`/`le`/`ie`/`sw`/`ew`. The client-side chip-label switch in `wacss.js` only prettifies `ct/eq/gt/lt/ge/le/...`, so an `egt` filter works but the chip shows the raw `egt`. For a polished bar, skip `-quickfilters` and drive filtering from the controller: read your own request params, build `-where`, and pass the raw params back as **dashless scalar keys** — `commonSearchFiltersForm` emits every dashless non-searchfield scalar as a hidden `<textarea>`, so the filter rides along with the grid's own search & paging.

### System tables & audit columns
- **Leading-underscore tables are framework/system tables:** `_pages`, `_templates`, `_users`, `_cron`, `_fielddata`, `_translations`, `_tabledata`. App/business tables have no leading underscore, and are often module-prefixed (`sb_task`, `modq_scripts`, `wcommerce_orders`).
- **Every record carries audit columns:** `_id` (PK), `_cdate` (created), `_edate` (edited), `_cuser` (creating user id), `_euser` (editing user id).

### ⚠ `executeSQL()` returns an ARRAY on success — never test it with `isNum()`
`executeSQL($sql)` returns `['query'=>…,'result'=>…]` when the statement ran, and an **error string** when it failed (`php/database.php` ~8728, via `setWasqlError`). The add/edit helpers return an **id**, so the usual `if(!isNum($id))` idiom is right for *those* — but applying it to `executeSQL` inverts the test: every successful statement looks like a failure, and every failure looks... also like a failure. Symptom seen in practice: a bulk importer reported "0 rows written" on runs that had in fact written 25,000 rows, so a genuinely broken batch was indistinguishable from a good one.
```php
$ret=executeSQL($sql);
if(!is_array($ret)){ /* $ret is the error string */ }
// one helper that covers both shapes:
function sqlOk($ret){ return is_array($ret) || isNum($ret); }
```
Two more traps in the same area, both of which fail **silently**:
- **MySQL error 1093** — `UPDATE t SET c=(SELECT count(*) FROM t WHERE …)` is rejected outright ("can't specify target table for update in FROM clause"). Wrap the aggregate in a derived table and JOIN it: `UPDATE t o JOIN (SELECT k, count(*) n FROM t GROUP BY k) x ON x.k=o.k SET o.c=x.n`. Reset the column first — a JOIN only touches rows that still match. Combined with the `isNum` bug above, this left a counter column at 0 for every row with no error anywhere.
- **A multi-row `INSERT` is all-or-nothing.** One oversized value (a `varchar(600)` handed 900 characters) aborts the whole statement under strict mode, so a 200-row batch loses 200 rows. Clamp values to the column width before building the SQL — `information_schema.columns` gives you `data_type` and `character_maximum_length` at runtime, so no hardcoded map is needed — and on failure retry the batch row-by-row to identify the offender instead of dropping the batch.
- **`addDBRecords` / `dbAddRecords` reject the whole batch on the first problem row** — two places: a pre-insert required-field check in `mysqlAddDBRecordsProcess` (`_cuser`/`_euser`/`_cdate`/`_edate` auto-filled; anything else empty → `return 0`, logged only to the browser console via `debugValue`), and the bulk `INSERT ... SELECT JSON_TABLE(...)` itself (one duplicate-key/FK/strict-mode row aborts all of it). Pass `-skiperrors` to survive both: bad required-field rows are dropped up front, and a failed bulk insert is retried row-by-row. Skipped rows → global `$mysqlAddDBRecordsResults['skipped']`, real count → `['inserted']` (see the `-skiperrors` option key above).

### DB result keys are always lowercased
WaSQL's MySQL layer lowercases **every** result-row key before returning it (`php/extras/databases/mysql.php`: `$key=strtolower($key); $rec[$key]=$val;`), regardless of the SQL's column casing. This matters most for raw `SHOW COLUMNS FROM t` results: the column name comes back as `$c['field']`, NOT `$c['Field']` — also `$c['null']`, `$c['key']`, `$c['default']`, `$c['extra']`, all lowercase. Reading the wrong case doesn't error, it just returns `null`, which silently breaks any guard built on it (see "Self-healing DB columns" below for the concrete failure mode).

### Self-healing DB columns
When a feature depends on a new column that may not exist yet on every install, check for it at runtime inside the function that needs it and `ALTER TABLE` inline instead of requiring a separate migration step:
```php
function myFeatureNeedsColumn(){
  $cols=getDBRecords("SHOW COLUMNS FROM _users");
  $have=[]; foreach($cols as $c){ $have[$c['field']]=1; }   // lowercase 'field' — see above
  if(!isset($have['my_new_col'])){
    executeSQL("ALTER TABLE _users ADD my_new_col TEXT NULL");
  }
}
```
- Use **`executeSQL($sql)`** for the DDL — it runs on the site's own default DB connection. (`sqlQueryResults` does not exist; don't confuse it with the per-engine internal helpers like `mysqlQueryResults`.)
- **⚠️ Get the casing right or the guard silently no-ops forever.** A guard written as `$have[strtolower($c['Field'])]=1` reads `$c['Field']` as null every time (since it's actually `$c['field']`), so `$have` is always empty and the guarded block runs on **every request**, not once. If that block contains a destructive statement (a cleanup `DELETE`, a re-seed), it fires repeatedly — this is exactly what caused a real bug where every newly-suggested record got wiped on every page load.

### `getDBFieldInfo($table)` — validate against the real column limits BEFORE the write
`getDBFieldInfo('mytable')` returns one entry per column, keyed by the **lowercased** column name (see "DB result keys are always lowercased"), and is cached per table — cheap enough to call on every write path. The keys worth knowing:
- **`_dbtype`** — the bare type (`varchar`, `int`, `decimal`). Note it is only split off the declaration when the type ends in `)`, so an unsigned column arrives whole as `int(11) unsigned`; pull the leading word with `preg_match('/^([a-z]+)/',...)` rather than comparing `_dbtype` directly.
- **`_dbtype_ex`** — the FULL declaration plus flags: `decimal(6,2)`, `varchar(50) NOT NULL`, `int(11) unsigned`. This is the only key carrying **precision/scale and signedness**, so it's what you parse for a numeric range.
- **`length`** — for `varchar`/`char` the max characters; for `decimal(6,2)` it is the **precision only** (`6`), and for `int(11)` it is the display width (`11`), which is *not* a value limit.
```php
$info=getDBFieldInfo('my_table');
// decimal(p,s) max = 10^(p-s) - 10^-s   →   decimal(6,2) = 9999.99
if(preg_match('/\((\d+)\s*,\s*(\d+)\)/',$info['story_points']['_dbtype_ex'],$m)){
  $max=pow(10,(int)$m[1]-(int)$m[2])-pow(10,-(int)$m[2]);
}
```
**Why bother:** MySQL here runs **`STRICT_TRANS_TABLES`**, so an over-length string or out-of-range number is **not** truncated/clamped — MySQL refuses the **whole statement**, meaning one bad field silently voids every other field written with it. `editDBRecord` then returns the DB message *with the full SQL appended* (`Out of range value for column 'story_points' at row 1: update … set story_points='546464…'`), and any code that surfaces that string hands the end user your UPDATE statement. Validate ahead of the write, message on the column name, and drive the matching HTML `max`/`maxlength` from the same helper so client and server can't disagree.

### Writing a real NULL: `'<sql>NULL</sql>'`, never PHP `null` and never `''`
An optional FK or date that the user left blank has to reach the DB as `NULL`. Both obvious ways are wrong, and they fail in opposite directions:

| what you pass | what happens |
|---|---|
| PHP `null` (or any non-numeric) on an **int/tinyint/real** column | `addDBRecord` refuses the whole write: `addDBRecord Datatype Mismatch: numeric field "org_id" is type "int" and requires a numeric value`. At least it's loud. |
| `''` on a **date/datetime** column | Silently stored as **1970-01-01**. The date branch runs `date('Y-m-d',strtotime($val))`, and `strtotime('')` is `false`, which `date()` treats as epoch. |

The framework's own escape hatch is a literal `<sql>…</sql>` wrapper, matched **before** every datatype branch in `addDBRecord` (`php/database.php` ~6393) and in `editDBRecord` (~8461), and emitted into the statement raw:
```php
$null='<sql>NULL</sql>';
$rec['owner_id']    = isNum($opts['owner_id'])   ? (int)$opts['owner_id']  : $null;
$rec['warranty_end']= isDate($opts['warranty_end'])? $opts['warranty_end'] : $null;
$rec['cost']        = isNum($opts['cost'])       ? $opts['cost']           : $null;
```
- Works uniformly for `int`, `date`, `datetime` and `decimal`, on **both** add and edit — one idiom, no per-type special cases.
- On an **edit** this is the only way to *clear* a value: simply omitting the key means "leave it alone", so a user who empties a field would see it silently keep its old value.
- The int, date, datetime and time columns also accept the literal string `'null'` (case-insensitive), but prefer the `<sql>` form everywhere rather than remembering which type takes which.
- `<sql>…</sql>` is general-purpose raw SQL, not NULL-specific — `'<sql>NOW()</sql>'`, `'<sql>col+1</sql>'` work the same way.
- **What runs as SQL (since 2026-12-23, bug #112).** *Harmless expressions* always run: `NULL`, numbers, quoted dates and date functions (`NOW()`, `CURDATE()`, `DATE_ADD(NOW(), INTERVAL 3 DAY)`…; the list is in `databaseIsSafeExpression()`). In date/datetime/time columns they also run without the tag. *Anything else* (columns, other functions, sub queries) needs the tag, and is stored as plain text when the visitor's request contains an `<sql>` tag anywhere.
- An expression without the tag is now refused with a `Datatype Mismatch` error string: `'hits+1'` on a number column in `editDBRecord`, or `'date(name)'` on a date column. Write `'<sql>hits+1</sql>'`.
- Still never copy stored visitor text into the tag, or build a tag from visitor text: `"<sql>{$rec['name']}</sql>"` runs it. A stored value that is itself a whole `<sql>…</sql>` also runs when a later request or cron copies it with `addDBRecord`/`editDBRecord`.

### `_pages.settings` — per-page config a site admin can edit at runtime
`_pages` has a **`settings`** column intended for exactly this: JSON config *belonging to one page*, so a feature can be tuned from the page's own UI with no DDL, no new table, and no deploy. Read/write it like any other column, from the page itself:
```php
$rec=getDBRecord(['-table'=>'_pages','-fields'=>'settings','name'=>pageValue('name'),'-nocache'=>1]);
$settings=strlen(trim($rec['settings']))?json_decode($rec['settings'],true):[];
$settings['my_feature']['some_key']=$value;                     // namespace under ONE key
$ok=editDBRecord(['-table'=>'_pages','-where'=>"name='mypage'",
	'settings'=>json_encode($settings,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)]);
if(!isNum($ok)){ /* $ok is the error string */ }
```
- **Namespace your keys and merge, never replace** — the field belongs to the page, not to your feature; a blind overwrite eats anything added later.
- **Type varies by install.** Newer cores provision it as `JSON` (`php/admin/appstore_functions.php` does `ALTER TABLE _pages ADD settings JSON NULL`), older ones as `mediumtext`. On a **mediumtext** install there is **no automatic `settings_ex`** sibling — you must `json_decode(...,true)` yourself. Handle both: prefer `settings_ex` when present, else decode.
- **Read with `-nocache`.** Two writers exist (your UI, and PostEdit) so a cached copy goes stale within a request; re-read after writing before re-rendering.
- **PostEdit mirrors `settings` as a local json file once the field holds a value** — so write it **pretty-printed**, or the mirrored file is one unreadable line that nobody can hand-edit or diff.
- `pageValue('settings')` also works, but it reads the request-time `$PAGE` global, so it is **stale immediately after your own write** — use it for display, not for read-modify-write.

## Named / secondary DB connections
The standard `getDBRecord`/`getDBRecords`/`getDBCount`/`addDBRecord`/`editDBRecord`/`executeSQL` functions hit the **current site DB**. To query a *different* connection registered in `config.xml` (e.g. a PostgreSQL warehouse named `pg_warehouse`, a HANA/c-tree source), use the **`db*` wrapper family** — the connection name is always the **first argument**. It dispatches through `dbFunctionCall()`, which looks the name up in the global `$DATABASE` array, detects its `dbtype` (postgres/hana/mssql/mysql…), loads the right engine, and runs the type-specific query. This — not `-dbname` — is the idiom real multi-source sites use.
```php
$rows = dbQueryResults('pg_warehouse', "SELECT ... LIMIT 50"); // raw SQL -> array of rows
$rec  = dbGetRecord('pg_warehouse', "SELECT pg_postmaster_start_time() AS started"); // one row
$n    = dbGetCount('pg_warehouse', ['-table'=>'foo','status'=>1]);
$grid = dbListRecords('pg_warehouse', ['-query'=>"SELECT ...", '-tableclass'=>'wacss_table is-striped']);
$ok   = dbExecuteSQL('pg_warehouse', $sql); // non-SELECT
```
- Returns an **error STRING** on failure (test `is_array($rec)` / `isNum()`, never truthiness).
- ⚠️ **…but a failed SELECT usually returns an EMPTY ARRAY, not a string** — so "no rows" and "the query blew up" are indistinguishable from the return value alone. Verified in `php/extras/databases/postgresql.php`: `postgresqlQueryResults()` `return array()` on both a failed connect and a failed `pg_query`. The real reason is left in **`$DATABASE['_lastquery']['error']`**, which every driver blanks on entry and fills on failure. **Checking it after every `db*` read is mandatory.** Use the accessor:
```php
$rows = dbQueryResults('pg_warehouse', $sql);
if(strlen(dbLastError())){ /* real failure - report it */ }   // '' = genuinely 0 rows
```
  `dbLastError()` / `dbGetLastError()` / `dbGetLast('error')` are the same call. **Fixed 2026-08-17 in core:** `dbGetLast()` read `$DATABASE['_last_']`, which is only ever written by `dbSetLast()` — a function nothing in the tree calls — so `dbGetLastError()` returned `''` for every failure ever. It now falls back to `$DATABASE['_lastquery']`, where the engine files actually record. On a core older than that date, read the array directly: `global $DATABASE; $err=trim((string)($DATABASE['_lastquery']['error'] ?? ''));`.
  `dbGetLast()` with no key returns the whole set — it also carries `query`, `start`/`stop`/`time` and the calling `function`, which is the cheapest way to time a remote query. Without this check a page reports `select * from no_such_table` as a successful empty result, and that bug survives for months because "broken query" and "legitimately empty table" look identical to the caller.
- PostgreSQL is a first-class `dbtype`; the engine lives in `php/extras/postgresql.php` and is auto-loaded — no manual `loadExtras`.
- Enumerate configured connections via `global $DATABASE; foreach($DATABASE as $name=>$info){ /* $info['dbtype'],['dbhost'],['dbname']… — NEVER print ['dbpass'] */ }`. Active connection = `$CONFIG['db']`.
- (Legacy: `getDBRecords(['-dbname'=>'x',...])` also exists — older ODBC-oriented path; prefer the `db*` wrappers in new code.)

### Same-server cross-database reads — schema-qualified `-table` (no `config.xml` entry)
When the *other* database is another schema on the **same MySQL server** and the site's DB user has `SELECT` on it, you don't need a `config.xml` connection or the `db*` family at all — a **schema-qualified table name is a first-class citizen** of the standard data-access layer. `isDBTable()`, `getDBFields()`, `getDBFieldInfo()`, `getDBQuery()` and `databaseListRecords()` all `preg_split('/\./',$table)` and emit `from {schema}.{table}` (unquoted). So:
```php
$recs = getDBRecords(['-table'=>'otherdb.members','-where'=>'site_id IN (4,5,6)','-nocache'=>1]);
$grid = databaseListRecords(['-table'=>'otherdb.members','-where'=>$where,
    '-listview'=>getView('member_record'),'-results_eval'=>'myExtra','-searchfields'=>'last_name,first_name']);
$rows = getDBRecords(['-query'=>"SELECT m.* FROM otherdb.members m JOIN otherdb.sites s ON s.site_id=m.site_id WHERE s.stake=4"]);
```
Full grid machinery (SQL paging, search, `-quickfilters`, `-listview` token substitution, `-results_eval`) works unchanged. **Do NOT wrap these in `siteScope()`** on a multi-tenant site — the other schema's tables aren't your local tenant tables. A **dashless non-column key** you pass (e.g. `'ward_site'=>$id`) is ignored by the WHERE builder but still echoed as a hidden field on the grid's paging form, so a cross-DB filter survives paging/search without extra wiring.
- **Cross-origin assets** (member photos etc. served by the other site) are still blocked by the calling site's `img-src`/CSP — serve them same-origin instead (a filesystem symlink into the docroot, or a proxy route), don't try to widen CSP from a page. **Unless the CSP itself is the thing you can edit** (an Apache `Header always set Content-Security-Policy` directive in a vhost conf you control, as with byuward/byustakes): then just add the other site's origin to `img-src`, e.g. `https://*.byustake.us` — a wildcard subdomain entry, matching the existing `https://*.paypal.com`/`https://*.venmo.com` style, covers every stake subdomain rather than one. **Diagnosing this**: a cross-origin image that loads fine via a direct/server-side fetch (curl, `file_get_contents`) but shows broken in the browser is the CSP-not-404 signature — confirm in browser devtools Network tab (Status column shows a blocked icon / "(blocked:csp)", not a 4xx/5xx) before chasing an upload/timing bug.
- **Prod caveat:** the production DB user needs the same `GRANT SELECT ON otherdb.*` — a dev grant doesn't imply prod.

### SQLite — joining across files with `attach` (added 2026-12-04)
Two SQLite files can be joined in one query, but **not by running `ATTACH` from page code**: `database.php` resets `$dbh_sqlite` on every `db*` call, so each query is a fresh connection and an `ATTACH` is gone by the next call. Instead put an **`attach`** attribute on the `<database>` tag; `sqliteDBConnect()` → `sqliteAttachDatabases()` attaches the files every time it connects:
```xml
<database name="earnings" dbtype="sqlite" dbname="/var/www/sqlitedbs/earnings.sqlite" readonly="1"
    attach="dg=/var/www/sqlitedbs/dumpgov/dumpgov.sqlite,x=/var/www/sqlitedbs/other.sqlite" />
```
```php
$rows=dbQueryResults('earnings',"SELECT e.*, g.govid_1 FROM earnings e JOIN dg.dumpgov g ON g.dist_id=e.dist_id");
```
- Pairs are `alias=/absolute/path`, separated by `,` or `;`. Alias = letters/digits/underscore (not `main`/`temp`). SQLite allows 10 attached files by default.
- **Attached files are read-only** on a `readonly="1"` connection (they inherit the mode). On a read-write connection they're attached as `file:…?mode=ro` **only if** the SQLite library has `USE_URI=1` in `PRAGMA compile_options`; otherwise they're attached normally. A `debugValue` warning is logged, once per request, only if the web user can actually write the file; a file it can't write is read-only in practice, so there's no warning. (On stage, `debugValue` output can surface in a page as an error, which is why it isn't repeated.) **Use `readonly="1"` for report connections** to guarantee it.
- A missing file or bad alias is skipped with a `debugValue` note. The connection still works, and queries that use that alias fail with `no such table`.
- **`readonly="1"` is the attribute that opens a SQLite connection read-only** (`$params['-readonly']`), not `dbmode`. Use it for files the web user can't (or shouldn't) write, such as files pushed in by another server. Since 2026-12-04 a read-only connection also skips the `PRAGMA journal_mode = wal` that `sqliteDBConnect` otherwise runs. That pragma is a write, so on a read-only file it could only fail with "attempt to write a readonly database".

### Merging a second event source into `getCalendar()`'s month grid — `-events`, not `-event_table` hacking
`getCalendar()` (core `php/common.php`) takes **either or both** `-event_table` (queries one local table itself) **and** `-events` (an array you already fetched, from anywhere — a cross-DB schema-qualified read, an API, hand-built records). Both feed the *same* per-day bucket, so you can show a foreign/other-source calendar alongside a local table without touching core or hand-rolling a `UNION` query:
```php
$calendar = getCalendar($monthyear, [
    '-event_table'         => 'calendar',
    '-event_table_filters' => ['site_id'=>commonSiteId()],
    '-events'               => myOtherSourceEvents(),   // array of ['name'=>...,'startdate'=>...] + any extra keys
]);
```
Each `-events` record only *needs* `startdate` + `name`; everything else you set on it (a custom `is_foo` flag, `group`, `icon`) rides through untouched into `$day['events']` for the view to read. If you don't set `_id`, one is generated with `getGuid()` (same as holidays/iCal entries) — a **non-numeric `_id` is the established in-codebase convention for "this calendar entry isn't a row in the local events table"**: the view's `event_time` block is already gated on `isNum($event['_id'])`, and giving your merged rows a non-numeric id (e.g. `'stake_'.$realId`) guarantees they can never collide with a real local `_id` if something later does `(int)$event['_id']`. **Caveat:** the view's edit-click affordance (`data-nav=".../addedit/<?=$event['_id'];?>"`) is *not* gated the same way — it's pre-existing behavior (holidays have always been clickable this way) so a user with edit rights can click a merged entry and land on a confusing add/edit form for a nonexistent row. Not a security issue (the id just matches nothing), but worth an explicit `renderViewIf` guard on `event_edit`-style views in new code if you want to avoid the rough edge.

### c-tree (FairCom): two separate paths — PHP/ODBC or Groovy/JDBC

A `dbtype="ctree"` connection can be reached **two** ways, and they share nothing:

1. **PHP over ODBC** — `php/extras/databases/ctree.php` (`ctreeQueryResults`/`ctreeExecuteSQL`, reached normally via `dbQueryResults($conn,$sql)`). Works wherever the **FairCom ODBC Driver** is installed and the `<database>` tag carries a full `connect="Driver={Faircom ODBC Driver};Host=…;Port=6597;…"` string. This is what `php/admin/sqlprompt*` uses.
2. **Groovy/JDBC** — the `<?groovy … ?>` island below. Use it when there is no ODBC driver on the box, or when you want ctreedb's stream-to-CSV behaviour.

> ⚠️ **PHP 8.4 turned every `odbc_*` handle into an object** (`Odbc\Connection` / `Odbc\Result`) instead of a resource, and a handle that has been **freed or closed stays an object**. So the framework's `commonIsResourceOrObject($h)` guard — used all over `ctree.php`, `hana.php`, `odbc.php`, `snowflake.php` — no longer tells you whether a handle is still *open*, and the second `odbc_free_result()`/`odbc_close()` now **throws** `Error: ODBC result has already been closed` (or `…connection has already been closed`) where PHP ≤8.3 quietly returned false. Two consequences:
> - **Never free a result in both the enumerator and its caller.** `ctreeQueryResults` did exactly that (it freed the handle `ctreeEnumQueryResults` had already freed) and every query fatal'd at `ctree.php:991`. Free through **`ctreeFreeResult()`**, which try/catches the double free.
> - **Always null the cached global after closing it.** `$dbh_ctree` is memoised by `ctreeDBConnect()` (`if(commonIsResourceOrObject($dbh_ctree)){return $dbh_ctree;}`), so a close that leaves the closed object in place hands the *next* caller a dead connection and `odbc_prepare()` throws on it.
> The same double-free shape is still present in `hana.php` (caller at ~327 frees what the enumerator at ~1813 already freed) — expect the identical fatal there under 8.4.

**Connection reuse on the PHP/ODBC path is opt-in per connection.** By default every `ctreeQueryResults()`/`ctreeExecuteSQL()` call opens its own `odbc_connect()` and closes it on the way out. To try pooling, add `persistent="1"` to that one `<database>` tag in `config.xml` (every attribute on the tag arrives in the driver as `-{attr}`); `ctreeReleaseConnection()` then leaves the handle open for the next request instead of closing it, and a reused handle is liveness-probed with `SQLTables` before being handed back.

> ⚠️ **The ceiling is workers × connections, not concurrent queries.** FairCom licenses concurrent *sessions*, and a persistent handle is held for the whole life of the php worker whether or not it is being used — so 50 apache/php-fpm workers against a 20-seat licence gives you `Maximum users exceeded` on an idle system. (That is what `ctree.php` writes `C:\bin\ctree_failed.txt` for.) Only turn it on where the worker count is at or below the seat count, and turn it on for one connection at a time.

> Also note `ctreeDBConnect()`'s legacy `odbc_pconnect()` block is **unreachable**, and not the way to enable this: `ctreeParseConnectParams()` sets `-single` unconditionally to `0`, and the branch above it tests `isset($params['-single'])` — which is true for a `0`. "Fixing" that `isset()` would silently flip every c-tree query on every site to a pooled connection. Use the `persistent="1"` attribute.

> ⚠️ **The PHP/ODBC path has no working query timeout — confirmed empirically, don't re-attempt this without a different mechanism.** `ctreeSetTimeouts()` is a no-op and `odbc_setoption(…, SQL_QUERY_TIMEOUT, …)` is silently ignored by the FairCom driver (both known from the code's own comments). FairCom's docs also state `QUERY_TIMEOUT=N` in the connect string should bound execution and take precedence over the DSN/ODBC.INI setting — but it doesn't in practice: live-tested 2026-09-04 by adding `;QUERY_TIMEOUT=30` to a `<database>` connect string and running `select top 8000 * from admin.dstdb` (one plain `odbc_prepare()`/`odbc_execute()` call — not a `SELECTPAGINATE` query, so `ctreeQueryResults()`'s batching loop never engages, ruling out "the timeout only bounds one batch" as the explanation). It ran **4.75 minutes** and returned normally, no timeout error at any point. **There is currently no in-process way to bound a c-tree/ODBC query's runtime.** A runaway query just runs until it finishes or PHP's own `max_execution_time` kills it with a fatal (`ctree.php:10-11`, 4200s). The only real fix would be moving long queries off the Apache request thread onto an out-of-band worker process (`WaSQL_Worker_1`) — not attempted, large effort, currently on hold. Full investigation, evidence, and the six related bugs: `ctree_fixes.md` + `/bugs` #38-#43.
>
> This is softened by a separate fix worth knowing about: **SQL Prompt used to let one long-running query wedge every other request from the same user** (`php/sessions.php`'s default `files` session handler holds an exclusive lock for the whole request, and nothing on the `admin.php`/SQL-Prompt path ever called `session_write_close()` before running a query — so a second tab, a reload, or a cancel attempt all blocked in `session_start()` behind the query they were trying to work around). Fixed in `sqlprompt_controller.php`: `session_write_close()` before every call that can run long (the py/Groovy/default query-execution branches; the `php>`/`py>`/`lua>`/`cmd>` escapes were removed 2026-11-19), reopening briefly afterward only where a later request needs `$_SESSION['sql_last_count']`/`debugValue_lastm']` persisted — captured into a local var first, since `session_start()` on reopen repopulates `$_SESSION` from the persisted store and would otherwise discard whatever accumulated during the closed window. The general pattern (**bracket any admin.php action that can run long with `session_write_close()`/`session_start()`, capture-before-reopen for anything written mid-call**) applies to any future long-running admin action, not just SQL Prompt.

**The Groovy/JDBC path — with two hard limits.**

Where the FairCom ODBC driver is not installed, `dbQueryResults()` cannot reach the connection at all. The idiom there is to build a `<?groovy … ?>` island and hand it to `evalPHP()`, which shells out to `groovy` (or `groovyclient`) → `groovy/db.groovy` → `groovy/ctreedb.groovy` → the FairCom JDBC jar in `groovy/lib`:
```php
// NOTE: the tags MUST be built by concatenation - a literal php close tag anywhere
// in a page field silently truncates the rest of that field (CLAUDE.md gotcha #2b).
$groovy  = '<'.'?'.'groovy'.PHP_EOL;
$groovy .= "def sql = \"\"\"\n{$sql}\n\"\"\"\n";
$groovy .= "recs = db.queryResults('{$conn}', sql, [:])\nprintln(recs)";
$groovy .= PHP_EOL.'?'.'>';
$rows = decodeJSON(evalPHP($groovy));   // db.queryResults merges $DATABASE[$conn] into the params map
```
Two ceilings bite on anything large:

| limit | value | where |
|---|---|---|
| JDBC statement timeout | **600 s** default | `groovy/ctreedb.groovy` — pass `querytimeout: N` in the params map to change it, `0` to disable. **Precedence trap:** `db.groovy` copies the connection's `config.xml` attributes over the params map *after* the caller's, so a `querytimeout` attribute on the `<database>` tag overrides what the caller asked for. |
| result materialisation | every row exists **3×** | groovy list → JSON string on the stdout pipe → decoded PHP array |

> **Persistent-server hang ("stopped responding, no errors"):** `dbGroovyQueryResults()` goes through the `groovy/server.groovy` daemon (128 handler threads since 2026-11-13, was 32). A c-tree call that never returns pins a thread **without throwing**, so nothing is logged. Before 2026-11-13, once every thread was pinned and the queue was full, the next request ran on the server's single dispatcher thread (`CallerRunsPolicy`), which froze the whole server; overflow now goes to one-off threads. Before restarting, `grep STUCK logs/groovy-server.log`: the stuck-request watchdog logs any request running more than 5 minutes, with its SQL and thread stack. The log appends across restarts as a rolling log capped by `<groovy_log_max_mb>` (default 10). Live view and controls: admin **Database → Groovy Manager** (`_menu=groovy`), which shows in-flight requests with stacks, request stats, a filtered log tail, and Start/Stop/Restart/Reload/Force Kill. Full details: `groovy/README.md`.

**Long queries through the persistent server (`dbQueryResults` on a `groovy="1"` connection), since 2026-11-13.** One number controls the whole chain: the caller's timeout. It is `'-timeout'=>seconds` if passed, otherwise a `timeout="N"` attribute on the `<database>` tag (e.g. `timeout="1800"` for a reporting connection), otherwise **300 s**. PHP waits that long, and also sends the value to the server as an `X-WaSQL-Timeout` header. The server then:
- sets the statement's `querytimeout` a few seconds lower (10%, between 1 and 10 s), so a query the caller has given up on is **cancelled** instead of running on. A `querytimeout` attribute on the `<database>` tag still wins;
- raises that request's STUCK threshold to the caller's timeout, so an expected 30-minute query isn't logged as stuck at 5 minutes;
- doesn't shut down for idleness while a query is running, and counts the moment a query finishes as activity.

Before this change, PHP's 300 s and ctree's 600 s defaults capped everything silently. When PHP gave up first, the log showed the misleading `/query error: insufficient bytes written to stream`. It now reads `client disconnected before the response was sent - request ran Ns, caller timeout was Ms`, and `/stats` records it as a 499.

**Results are streamed, not materialised (since 2026-11-13).** `dbGroovyQueryResults` sends `X-WaSQL-Stream: 1`. The server passes the driver a `rowsink` and writes each row as one NDJSON line as soon as it's read, so it never holds the result set. The stream ends with exactly one control line, a JSON *array* so it can never look like a row: `["end",n]`, or `["error","msg"]` when the query fails after rows were already sent. PHP (`dbGroovyHttpStream`) decodes the lines as they arrive. **No end line means the result is incomplete**, and PHP returns an error string rather than partial rows. An error before the first row still comes back as the normal `{"success":false,…}` reply, so the reload/retry logic is unchanged. If the caller hangs up, the next write fails and the query stops at once. The return value of `dbQueryResults` is unchanged (same NULLs, numbers and date format, because the server's own JSON converter is used). PHP still holds the final array: that is the PHP memory limit's problem, not the shared server's. The `3×` row in the table above applies only to the `<?groovy … ?>` island path.

For results too big for PHP memory, use `'-process'=>'fn'` (each row goes to `fn($row)` as it arrives, nothing is kept, the row count is returned, same as native c-tree) or `-filename` (the server writes the CSV). Without either, a result that reaches 85% of `memory_limit` is stopped with an error string naming both, not a fatal. Note that on the Groovy path `-filename` returns the **file path**, while native `ctreeQueryResults` returns the **row count**, so code moved between the two paths must not assume either.

**Connection caps (since 2026-11-13):** at most `max_connections` concurrent requests per `<database>` (c-tree default 16, env `WASQL_GROOVY_CTREE_MAX_CONNECTIONS`; other types uncapped unless set), and at most `max_user_connections` per caller (default a quarter of that; every cron/CLI script counts as the one user `cli`). Extra requests wait in line. If no slot frees up before the caller's timeout, the result is `dbGroovyQueryResults error: Busy: all N connections to 'X' are in use ...`, an HTTP 503 from the server. Set `max_connections` within the FairCom licence. Details: `groovy/README.md` → *Connection caps*. **A web page should still not wait 30 minutes:** Apache/PHP-FPM proxy timeouts and the browser give up first. Run long queries from cron, or with `-filename`.

Measured against a production c-tree source: **~40 s per 100,000 single-column rows** end to end. A few hundred thousand rows will blow past any HTTP client's read timeout long before the query itself is the problem.

**For anything that could be big, stream to CSV instead.** `ctreedb.queryResults` writes rows straight to disk as it fetches them when you pass `filename`, and returns only the path — nothing but a filename crosses the pipe:
```php
$params = "[filename: '".addslashes($csvfile)."', fetchsize: 5000]";
// …same island, with $params in place of [:]
```
Then walk the file with `fgetcsv()` — you get an exact row count for the cost of one pass while materialising only the rows you actually display. Note the header row carries a **UTF-8 BOM** (ctreedb writes one for Excel), so strip `\xEF\xBB\xBF` off the first column name. Split the work into two helpers — one that returns rows in memory for small results, one that streams to CSV for large ones — so each caller picks per query.

> ⚠️ **Never treat the CSV existing as success.** ctreedb opens the writer and stamps the BOM *before* it calls `executeQuery`, so any failure — bad column, statement timeout — leaves a 3-byte file on disk. `file_exists()` then passes, the file parses as a header row with no data, and a hard error is reported to your caller as a perfectly ordinary **empty result set**. Success is signalled by ctreedb *printing the filename it wrote*: compare the **last line** of `evalPHP()`'s output against your path. Don't substring-match — the failure path returns `evalGroovyCode`'s HTML block, which quotes the generated script and therefore contains the path too, just never at the end.
>
> This is also why `ORDER BY` is where a c-tree statement timeout bites: it forces the engine to sort the entire result before yielding row one, so the timeout fires inside `executeQuery` rather than partway through the fetch loop.

### TLS / certificate authentication on a connection
Every attribute on a `<database>` tag is copied into the driver's params as `-{attr}` (`snowflakeParseConnectParams`, `postgresqlParseConnectParams`, `mysqlParseConnectParams`, `hanaParseConnectParams`, `oracleParseConnectParams`; elastic reads `$DATABASE[...]` directly), so cert auth is pure `config.xml`, with no code per site. Shared attribute vocabulary:

| attribute | meaning |
|---|---|
| `dbcert` | client cert (mysql/pg/elastic), **or** cert+key in ONE PEM (hana `authenticationX509`), **or** the PKCS#8 private key (snowflake key-pair/JWT) |
| `dbkey` | client private key, when the driver wants cert and key separately (mysql/pg/elastic). Ignored by hana, with a warning |
| `dbcertpass` | passphrase protecting the key |
| `dbca` | CA bundle used to verify the *server* (hana → `sslTrustStore`; elastic → turns verification on) |
| `dbcapath` | directory of CA certs (mysql only) |
| `dbcipher` | cipher list (mysql only) |
| `dbauth` | snowflake authenticator — defaults to `SNOWFLAKE_JWT` whenever `dbcert` is set |
| `dbsslmode` | pg `sslmode`. Auto: `verify-full` if `dbca` set, `require` if only cert/key set, else the old `disable` |
| `dbssl` / `dbsslverify` | `dbssl="1"` forces TLS with no client cert (mysql, hana `encrypt=TRUE`, oracle `TCPS`). `dbsslverify="0"` relaxes server cert checking (mysql self-signed, hana `sslValidateCertificate=FALSE`, oracle `SSL_SERVER_DN_MATCH=FALSE`); on elastic, `dbsslverify="1"` turns verification on |
| `dbwallet` | oracle only: wallet directory → `(SECURITY=(MY_WALLET_DIRECTORY=…))`, built descriptor switches to TCPS/2484, and with no user/pass the login uses `OCI_CRED_EXT` |
| `dbcertdn` | oracle only: expected server DN → `SSL_SERVER_CERT_DN` |

**A hand-written `connect` attribute always wins.** snowflake, postgres, hana and oracle only *add* keys the connect string doesn't already name (case-insensitive; oracle skips a descriptor that already has a `SECURITY` section), so existing `connect="…"` connections behave exactly as before.

```xml
<!-- snowflake key-pair auth: dbpass is no longer required -->
<database name="snowflake_prod" dbtype="snowflake" dbname="SNOW_DSN" dbuser="SVC_WASQL"
    dbcert="/etc/wasql/certs/snowflake_prod.p8" dbcertpass="xxx"
    dbaccount="ab12345" dbwarehouse="WH" dbschema="PUBLIC" dbrole="RPT" />
<!-- postgres client cert -->
<database name="pg_ods" dbtype="postgresql" dbhost="db.x.com" dbname="ods" dbuser="svc"
    dbcert="/etc/wasql/certs/ods.crt" dbkey="/etc/wasql/certs/ods.key" dbca="/etc/wasql/certs/ca.crt" />
```
Gotchas, all real:
- **The key must be readable by the apache user** — `0400 root:root` fails as a generic auth error. All three drivers now pre-check and log the true reason (missing vs. unreadable) via `debugValue`.
- **Snowflake:** the private key can't be passed as a password, so it goes into the ODBC connect string (`AUTHENTICATOR=SNOWFLAKE_JWT;PRIV_KEY_FILE=…;PRIV_KEY_FILE_PWD=…`) and user/pass are then passed to `odbc_pconnect` as **empty strings** — PHP wraps the string as `DSN=<string>;UID=…;PWD=…` if they aren't, which the driver manager misreads as a DSN name. The *public* key must be registered on the Snowflake user (`ALTER USER x SET RSA_PUBLIC_KEY='…'`).
- **Snowflake `snowsql="1"` connections** use the CLI, not ODBC: the generated config gets `private_key_path=` + `authenticator=SNOWFLAKE_JWT`, and the passphrase goes through the `SNOWSQL_PRIVATE_KEY_PASSPHRASE` env var (snowsql refuses to read it from the config file).
- **Postgres:** libpq **rejects a key file that is group/world readable** — `chmod 0600`. `pg_hba.conf` needs `cert` or `clientcert=verify-full`. `sslpassword` needs libpq 14+; on older libpq an encrypted key fails with "invalid connection option".
- **MySQL:** mysqli has no connect string, so `mysqli_ssl_set()` runs between `mysqli_init()` and `mysqli_real_connect()` (`mysqlSetConnectSSL`). Client-cert *auth* also needs `ALTER USER … REQUIRE X509`. mysqlnd does **not** read `[client]` from `my.cnf`, so the attributes are the only route.
- Passwords/passphrases are masked in snowflake's connect-error dumps (`snowflakeMaskConnectParams`) — keep using it if you add error paths.
- **Python side (`python/snowflakedb.py`)** mirrors the same `dbcert`/`dbcertpass`/`dbauth` attributes, but the connector is `snowflake-connector-python`, not ODBC: the key is loaded with `cryptography` and handed over as DER bytes in `private_key` (plus `authenticator=SNOWFLAKE_JWT`, and `password` is dropped). If `cryptography` isn't installed it falls back to `private_key_file`/`private_key_file_pwd`, which needs connector 3.6+. Helpers match the php names — `certFileCheck`, `certValue` (params, then `CONFIG['dbcert_snowflake']`/`CONFIG['snowflake_dbcert']`), `loadPrivateKey`, `maskConnectParams`.
- **HANA:** `hanaAddConnectSSL` rewrites a bare DSN to `DSN=…;` so the driver keywords can ride along. Needs HANA client **2.4+** for `authenticationX509`, plus a server-side X.509 PSE and `CREATE USER … WITH IDENTITY 'CN=…' ISSUER '…' FOR X509`. With no `dbuser`/`dbpass` both become `''`, which is the same empty-string rule as snowflake's ODBC path.
- **Oracle:** external (cert-only) auth needs `IDENTIFIED EXTERNALLY AS 'CN=…'`, `SSL_CLIENT_AUTHENTICATION=TRUE` on the server, and `SQLNET.AUTHENTICATION_SERVICES=(TCPS)` in the *client* `sqlnet.ora`. **PHP refuses `OCI_CRED_EXT` on Windows.** Easy Connect strings get no TLS keys; use a descriptor.
- **Elastic:** client certs are general `postJSON`/`postBody` options in `php/common.php` (`-certfile`/`-keyfile`/`-keypass`). Server verification stays off unless `dbca` or `dbsslverify="1"` is set, to keep existing behavior.
- **MSSQL has no client-cert login**, so there is nothing to add. TLS already exists (`encrypt`, `trust_server_certificate` attributes), and the passwordless route is Kerberos/Windows auth: omit `dbuser`/`dbpass` and `sqlsrv_connect` uses integrated auth (on Linux it needs a `kinit`/keytab ticket for the apache user).
- **Not covered:** the *main* site DB connection for mysql (`databaseConnect()` in `php/database.php`) takes only host/user/pass/dbname and has no TLS support. Its TLS keys are parsed but unused, so named connections only. Also untouched: firebird/memgraph/ctree (no cert-auth mechanism), generic `odbc` (put driver cert keywords in the DSN/`connect` yourself), and file-based drivers where certs are meaningless.

---

## Polyglot islands — running another language inside a page field

Any page field that `evalPHP()` processes (`body`, `functions`, `controller`, a view) can contain an island in a language **other than PHP**. Syntax: the language token is the first word inside the `<? … ?>` block.

```
<?ruby
  puts "hello from ruby #{RUBY_VERSION}, logged in as " + wasqlUser("username")
?>
```

- **Recognized tokens** (regex in `php/common.php` ~L10597): `python`/`py`, `perl`/`pl`, `ruby`/`rb`, `lua`, `node`/`nodejs`, `R`/`rscript`, `tcl`, `julia`/`jl`, `groovy`, `bash`, `sh`, `powershell`/`pwsh`/`ps1`, `vbscript`/`vbs`. `<script type="php">…</script>` is also accepted as a PHP island.
- **How it runs:** `evalPHP` strips the token, calls `commonGetLangInfo()` for `{exe, ext, comment, shebang}`, then dispatches to a per-language `eval<Lang>Code()` (Julia, Tcl, R, **Ruby**, Python, Perl, Lua, Node, Bash, PowerShell, Groovy, VBScript). Anything without a dedicated function falls through to a generic "write temp file, shell out to `exe`, splice `stdout` back in" runner. **The island's stdout replaces the `<? … ?>` block** — so `print`/`puts`/`println`, not `return`.
- **WaSQL globals are injected** as native values before your code runs: `USER`, `CONFIG`, `PAGE`, `TEMPLATE`, `PASSTHRU`, `DATABASE`, `REQUEST`, `SESSION`, `SERVER`, `CRONTHRU` (JSON-serialized in PHP, base64'd onto the script, decoded there). Convenience accessors `wasqlUser("k")`, `wasqlConfig("k")`, `wasqlPage("k")`, `wasqlPassthru(0)`, … are defined too. Add more with `$CONFIG['eval_globals']`.
- **Prerequisite:** the interpreter must be on the server's `PATH` (`ruby`, `python3`, `julia`, `groovy`, …). Not installed by WaSQL — same bar as the Julia/Groovy ports.
- **Cost:** a fresh interpreter process per island, per request (no daemon). Fine for glue; don't put one in a tight loop.
- **`$CONFIG['includes'][<ext>]`** lets a site preload one script file into every island of that language (imported as `page`).
- **Single-pass scan:** `evalPHP` matches every `<? … ?>` island in a field *once*, up front, then substitutes results. An island **emitted by a helper's return value** (e.g. a `functions` builder that returns a string containing `<?python … ?>`) is spliced in *after* the scan and is **never executed** — it renders as literal text. To run another language from model code, call `commonGetLangInfo($tag)` + the matching `eval<Lang>Code($lang,$code)` directly (set `$lang['evalcode_md5']` first). The admin Tests → Languages tab (`php/admin/test_functions.php` → `testLangRun()`) does exactly this.

### Database access from an island

Each language that ships a driver set has a sibling directory — `ruby/`, `python/`, `R/`, `Tcl/`, `lua/`, `julia/`, `groovy/` — with the same shape: `common` (helpers), `config` (`config.xml` reader), `db` (dispatcher), `{mysql,postgres,sqlite,mssql,snowflake}db` drivers, `<lang>info`. The dispatcher resolves `conn_name` against `config.xml` and loads the driver for that `dbtype` **on demand**, so a page that never queries needs none of the driver libraries installed. **The call name and return shape are NOT uniform across the ports** (verified against the source):

| lang | call | returns |
|---|---|---|
| Ruby | `dbQueryResults(conn, sql)` / `db_query_results` | `{ "columns"=>[…], "rows"=>[{col=>val},…], "count"=>n }` — plus `results_as_table` / `results_as_csv` |
| Lua | `dbQueryResults(conn, sql)` | `{ columns={…}, rows={{…}}, count=n }` |
| R | `dbQueryResults(conn, sql)` | a `data.frame` (`rows$colname`) |
| Tcl | `dbQueryResults conn sql` | `array get` form: `$res(rows)` = count, `$res(<i>,<col>)` = value |
| Python | `db.queryResults(conn, sql)` | a `list` of row `dict`s (`db`, `common`, `config` are auto-imported) |
| Julia | `db.queryResults(conn, sql)` | a JSON **string** by default → `JSON3.read(res)` |
| Groovy | `db.queryResults(conn, sql, [:])` | a JSON **string** by default → `new JsonSlurper().parseText(json)` |

```
<?ruby
  res = dbQueryResults("mydb", "SELECT username, email FROM _users ORDER BY _cdate DESC LIMIT 10")
  puts results_as_table(res)          # or results_as_csv(res)
?>
```

The admin **Tests → Languages** tab (`/php/admin.php?_menu=test`) has a live, per-language sub-tab demonstrating each of these against `_users`.

Driver libraries are **not** bundled (same as R's `install.packages` / Lua's `luarocks`):

| lang | mysql | postgres | sqlite | mssql | snowflake |
|---|---|---|---|---|---|
| Ruby | `gem install mysql2` | `gem install pg` | `gem install sqlite3` | `gem install tiny_tds` | `gem install ruby-odbc` |

> ⚠️ A failed island returns an HTML error block (red banner + the generated script), not your data — check for it the way the c-tree/Groovy note above describes. A **DB** call inside the island raises in that language and surfaces in that block.

---

## Views & templates (deep)
- A `body` field is a set of named `<view:name>...</view:name>` blocks. **Defining a view never outputs it** — WaSQL extracts every block into a registry and the block text is removed from where it sits. It only appears when a `renderView`/`renderViewIf`/`renderEach` call names it, or `setView()` selects it as the page output.
- **Nesting `<view:>` blocks is purely cosmetic** (for readability). An inner block still only renders where something explicitly calls it. Don't expect an inline nested view to appear in place.
- Render functions: `renderView($name[,$data[,$var]])`, `renderViewIf($cond,$name[,$data[,$var]])`, `renderViewIfElse($cond,$a,$b,...)`, `renderViewSwitch($val,$map,...)`, `renderEach($name,$array[,$var])`. The view name and loop-var name are independent: `renderEach('photo',$product['photos'],'photo')`.
- `getView($name)` returns a view's raw string (used to feed `-fields`/`-listview` in form options). Wrap in `evalPHP(getView(...))` when the view layout contains PHP to evaluate.
- **`renderView($name,$data)` exposes `$data` inside the view as `$params`** (the whole passed value — array, string, etc.). Access it as `$params['title']` etc., or rename it with the `-alias` opt (`renderView('addedit',$data,'row')` → `$row` in the view). There is also a `-format=>'addeditdbform'` opt that renders the view's `[fieldname]` layout as an `addEditDBForm` (pass `-table`).
- **⚠️ A view is evaluated in an ISOLATED scope, not the body's scope — even though the body syntax makes it look like plain inline PHP.** `renderView`/`renderViewIf`/`renderEach` build a brand-new PHP snippet containing only `global $USER;`/`$PAGE;`/`$TEMPLATE;`/`$key = $VIEW_KEY;`/`$params (or your -alias) = $VIEW_PARAMS;`, then `evalPHP()` that (verified `php/common.php` ~L8702-8713). **Only those five names are visible inside `<view:...>` markup** — any other variable computed earlier in the body (`<?php $count=...; ?>` sitting above the view block) is invisible inside it, silently evaluating to `null`/empty rather than erroring. Fix: pass it through explicitly.
  ```php
  <?php $survey_abandoned_count=portalSurveyAbandonedCount(); ?>
  <view:survey_cleanup_btn>
    <button ...><?=$survey_abandoned_count;?></button>  <!-- ✗ undefined inside the view -->
  <\view:survey_cleanup_btn>
  <?=renderViewIf($cond,'survey_cleanup_btn');?>                                          <!-- ✗ nothing passed -->
  <?=renderViewIf($cond,'survey_cleanup_btn',$survey_abandoned_count,'survey_abandoned_count');?> <!-- ✓ passed + aliased -->
  ```
  This is the same rule as the `-alias` bullet above, stated as a trap: it's not enough for the variable to merely be *in scope near* the view in the body — it must be an explicit `renderView*` argument.
- **⚠️ `<view:>` blocks are only registered in `$VIEWS` during BODY rendering, NOT when the controller/functions run.** So a function that calls `getView('..._fields')` or `renderView(...)` must be invoked from the **body** (inside a `<view:>` block), not precomputed in the controller — calling too early throws `renderView Error: There is no view named X` and `getView` returns empty. Idiom: the controller just routes and `setView('form',1); return;`, and the body block builds it: `<view:form><?=pageAddEditForm($tab,$id);?></view:form>`. Grid/`databaseListRecords` builders that don't touch `getView` are fine to call from the controller.
- **Everything else — a plain variable the view just reads — belongs in the controller, not inline in the body.** Don't drop a bare `<?php $x = ...; ?>` island into a `<view:>` block to compute a value the markup below it consumes; add the assignment to the matching controller branch (usually `default`) alongside the page's other variables, and let the body just reference `$x`. This keeps the MVC split real: controller/functions = data, body = presentation only. (The `getView`/`renderView`-from-body rule above is the one narrow exception, because that registry genuinely doesn't exist yet in the controller.)
  ```php
  // ✗ computed inline in the body, next to the markup that uses it
  <div class="hero-actions">
    <?php $groupme=function_exists('indexSiteSocialLinks')?trim(indexSiteSocialLinks()['groupme'] ?? ''):''; ?>
    <?=renderViewIf(strlen($groupme),'hero_groupme_tile',$groupme,'groupme');?>
  </div>

  // ✓ controller (default case), body just reads $groupme
  case default:
    $groupme=function_exists('indexSiteSocialLinks')?trim(indexSiteSocialLinks()['groupme'] ?? ''):'';
    setView('default');
  break;
  ```

### Conditional views: prefer `renderViewIf`/`renderViewIfElse` over inline ternary HTML
**Prefer a named `<view:>` + a conditional render over an inline `<?=$cond ? '<html…>' : '<html…>';?>` ternary.** The ternary crams two chunks of escaped HTML onto one line — unreadable and easy to break. A view keeps the markup as real, editable HTML and the branch as a one-liner. Exact signatures (verified in `php/common.php`):
- `renderViewIf($cond, $view[, $params[, $opts]])` — renders `$view` when `$cond` is truthy, else returns `''`.
- `renderViewIfElse($cond, $viewIf, $viewElse[, $params[, $opts]])` — renders `$viewIf` when truthy, otherwise `$viewElse`.
- `$params` is the value exposed inside the view. **The trailing string arg is the alias — the variable name the passed data is bound to *inside* the view** (no leading `$`); default is `$params`. It's the same mechanism as `renderView`'s 3rd arg and `renderEach`'s loop-var name. So `renderViewIfElse($cond,'a','b',$info,'info')` → read `$info[key]` inside; `renderViewIfElse($cond,'a','b',$info,'rec')` → read `$rec[key]` inside (same data, different variable name). Whatever you pass as the data becomes that variable, so pass a sub-array (`$info['1st_counselor']`) when you want a generic view to read generic keys (`$info['picture']`).
- **The data arg doesn't have to be an array — a plain scalar works too**, and shows up inside the view as that exact scalar under the alias name (no need to wrap a single value in `array('key'=>$val)` just to unwrap it again inside the view). `renderViewIf(strlen($groupme),'hero_groupme_tile',$groupme,'groupme')` → inside the view, `$groupme` is the string directly (e.g. `<a href="<?=encodeHtml($groupme);?>">`), not `$groupme['groupme']`. Reach for the array form only when the view needs more than one field.
- To pass **extra keys** to a reused view (e.g. per-card `initials`/`avatar` for one generic `avatar` view), use the array form of `$opts`: `-alias` sets the variable name and any **dashless keys are merged into the params** (only when that key is empty in the data): `renderViewIfElse($cond,'leader_picture','avatar',$person,array('-alias'=>'info','initials'=>'B','avatar'=>'ward-avatar-bishop'))` → inside, `$info['picture']` (from `$person`) and `$info['initials']`/`$info['avatar']` (from opts).

**Instead of** an inline ternary:
```php
<?=strlen($info['1st_counselor']['picture']) ? '<img src="'.encodeHtml($info['1st_counselor']['picture']).'" alt="">' : '<div class="ward-avatar ward-avatar-c1">1</div>';?>
```
**do** this:
```php
<view:leader_picture>
  <img src="<?=encodeHtml($info['picture']);?>" alt="" onclick="wacss.showFilePreview(this);">
</view:leader_picture>
<view:avatar><div class="ward-avatar"><?=encodeHtml($info['initials']);?></div></view:avatar>

<?=renderViewIfElse(strlen($info['1st_counselor']['picture']),'leader_picture','avatar',$info['1st_counselor'],'info');?>
```
- **⚠️ The closing tag MUST be the named form `</view:name>`, NOT a generic `</view>`.** The parser matches `<view:name>(.+?)</view:\1>` with a backreference (`php/common.php` ~L8043), so a bare `</view>` silently fails to register the block and you get `renderView Error: There is no view named X`.
- **FIXED 2026-10-15 in core (bug #55) — an EMPTY view (`<view:none></view:none>`) used to never register.** The extraction regex's contents group was `(.+?)`, so the literal tags stayed in the field and were echoed into the page (seen 2026-10-15 on dev-jira inside an AJAX partial), and naming it as the else-branch of `renderViewIfElse` failed with 'no view named X'. It is now `(.*?)`: an empty view registers as `''` and renders nothing. On an older core, use `renderViewIf` (returns `''` when false) rather than a blank else view.
- **Reuse one generic view for many callers.** Because the alias renames the passed data, a single `<view:avatar>`/`<view:leader_picture>` can serve all four bishopric cards — pass each person as the params and let the view read `$info` (or whatever alias). Don't clone a near-identical view per card.

### `setView($name)` vs `setView($name, 1)`
- **The second arg `1` clears all previously-set views**, making `$name` the only view rendered. `setView($name)` (no `1`) is **cumulative** — it ADDS to the list, so multiple `setView` calls render multiple views in order.
  ```php
  setView('default');              // list = [default]
  if(isUser()){ setView('user'); } // list = [default, user] — BOTH render
  setView('login', 1);             // list = [login] — clears the rest, only login renders
  ```
- **The first arg can be a string (one view) OR an array (multiple views)** — `setView(['header','content','footer'])` sets several at once (combine with `1`: `setView(['header','content'], 1)`).
- For AJAX/partial responses and login/error short-circuits use `setView($name, 1)` so only that one view renders; always follow with `return;`. (The chrome-less output for AJAX comes from the `/t/1/` blank template, not from this arg.)

### ⚠️ Controller variables do NOT reach a NESTED view — pass them under their own name
A view selected by `setView()` renders in the body's scope, so it reads controller variables directly (`$myModel`). A view reached through `renderView()` from inside another view does **not** — `renderView` evaluates the view in its own scope where only `$params` (plus any `-alias`) exists. The symptom is silent: no error, no "no view named X", just an **empty block where `renderEach` should have output rows**, because the array it was handed was undefined.

This bites hardest on the standard "one partial, two routes" shape — a `tiles` view rendered inline on the full page AND returned on its own for an AJAX refresh. Make it work in both paths by aliasing the params back to **the same name the controller used**:
```php
// controller — the model's variable name is the contract
$rearviewModel = ['periods'=>..., 'extras'=>...];
setView('tiles',1); return;                     // AJAX: body scope, $rearviewModel is visible
```
```php
<view:default>
  <div id="tiles_div">
    <?=renderView('tiles',$rearviewModel,'rearviewModel');?>  <!-- alias == controller var name -->
  </div>
</view:default>
```
Now the `tiles` view body reads `$rearviewModel` unchanged in both paths. Without the third argument it would have to say `$params` — which then breaks the `setView` route.

### Templates
- A page is wrapped by the `_templates` record named in its `template_id` field. Templates have the same `body`/`functions`/`css`/`js` fields and drop the page in with `<?=pageValue('body');?>`.
- Template meta helpers (`templateMetaTitle/Description/Keywords/Image/Site`, `templateActiveMenu`) are **per-site copies defined in each template's `functions`**, not framework built-ins — they read from `global $PAGE`.
- **⚠️ The template's `<head>` renders BEFORE the page's `controller` runs.** Verified independently across four sites (curlyqr, wired, byuward, the Idea Garden). A controller doing `global $PAGE; $PAGE['title']='...';` has **zero effect** on `<title>`/og/twitter tags — by the time the controller executes, the template body (which includes `<head>`) has already been emitted using whatever `$PAGE['title']`/`$PAGE['meta_description']` held at bootstrap (typically a stale/blank DB column). All per-page SEO meta — including *dynamic* per-record titles like an article or product page — must be computed in the **template's `functions`**, switching on `$PAGE['name']` (and `global $PASSTHRU;` for the id/slug segment) rather than relying on anything the controller set. For a dynamic page, look the record up directly inside the template function itself (`getDBRecord(...)` keyed off `$PASSTHRU[0]`, static-cached so title/description helpers don't each re-query) — don't assume you can push that data over from the controller. Symptom when this bites you: every page's `<title>` shows a short, generic, or stale string (often literally the page's raw `name` or an old admin-seeded default) no matter what the controller sets.
- A page's own `css` and `js` fields are **auto-injected by the framework** when the page renders. Do NOT manually `<link>`/`<script>` a page's own css/js. (Framework asset bundles and extras like `chart.min.js` are a different thing and fine to include.)

### Page routing: `name` vs `permalink` — both are live URLs
- `_pages` has two independent, equally-live routes to the same record: the URL segment is matched against `name` **OR** `permalink` (`WHERE permalink='{$view}' OR name='{$view}'` in `php/index.php`'s page lookup). Either one resolves the page — `permalink` isn't just a cosmetic/SEO field, it's a second exact-match route.
- **This bites raw-text endpoints with a dotted extension** (`robots.txt`, `sitemap.xml`, `llms.txt`, a `.well-known/...` file, etc.). If the page's `name` is the bare word (`sitemap`) and its `permalink` happens to hold a *different* extension than the URL being requested (e.g. `permalink='sitemap.txt'` but the crawler/browser requests `/sitemap.xml`), the lookup matches neither `name` nor `permalink` and 404s — even though `/sitemap` (no extension, matching `name` directly) works fine. The fix is exact: set `permalink` to the *literal full string* the URL will actually contain (`sitemap.xml`, not `sitemap` or `sitemap.txt`).
- **A page added via the admin "Add New" screen may seed `permalink` with a stub value that doesn't match your intended route** — don't assume it's blank. Always check/set `permalink` explicitly for any page meant to be reached by a URL with a file extension, and verify live (`curl`/`Invoke-WebRequest` the exact URL you documented, e.g. in `robots.txt`'s `Sitemap:` line) rather than trusting that the bare page name resolving means the extensioned URL does too.
- **A bare `href="sms:…"`/`href="tel:…"` link can spawn unbounded thin/duplicate pages under an SEO crawler.** Some crawlers (confirmed with a real SEO auditor) don't recognize less-common URI schemes like `sms:` and resolve the href as a *relative path off the current directory* instead of an absolute URI — `href="sms:5551234567"` on `/doc/callings` becomes a crawled `/doc/sms:5551234567`. If that action falls through to a page's `default:` case, every phone number on the page becomes its own indexable-looking blank page (one per record — unbounded). Fix at the **template-function** level (same head-before-controller access to `global $PASSTHRU;` as `templateMetaTitle`): have `templateMetaRobots()` check `$PASSTHRU[0]` against the page's known/whitelisted actions and return `'noindex, nofollow'` for anything else, so the flood is excluded regardless of how many a crawler manages to guess. Belt-and-suspenders: also add `rel="nofollow"` to the `sms:`/`tel:` anchors themselves. Note the audit tool itself will likely keep "failing" those URLs in its own report the same way it flags an intentionally-`noindex`'d private page (e.g. a login-gated portal) — that's the tool not honoring the robots meta, not a sign the fix didn't work; verify with `curl` against the live `<meta name="robots">` output instead of re-running the audit.
- **`wardClamp($s,$min,$max,$pad)`-style length-clamp helpers: an empty-string `$pad` silently disables padding.** A common pattern (`if(strlen($s)<$min && strlen($pad)){...pad...}`) means passing `''` as pad makes the `strlen($pad)` check always false, so a too-short string can never reach `$min` — it'll keep failing a "title too short" SEO check no matter what. Always pass real fallback text as the pad argument, even in a branch you don't expect to hit the minimum often.

### ⚠ A URL path segment can never contain a space — Apache 403s before PHP runs
The rewrite folds the request path into the **`passthru` query string**, and that decodes `%20` back into a real space. Apache 2.4 then refuses the request outright: `AH10411: Rewritten query string contains control characters or spaces` — a **403 "You don't have permission to access this resource"** that never reaches PHP, so there is nothing in the PHP error log and the page/controller is never entered. Confirmed live: `/t/1/mypage/filter/(not%20set)` → 403, `/t/1/mypage/filter/Corporate` → 200.

This bites the moment a **data value** travels as a path segment — a chart label drilled down on, a department name, a status like "This week", an OS string like "Windows 11 Pro". Percent-encoding does **not** save you, and neither does `rawurlencode()`. Options:
- **Encode to a path-safe token:** base64url with a marker prefix, so the value can hold spaces, slashes, accents, anything.
```php
function pageEncodeKey($v){ return 'k_'.rtrim(strtr(base64_encode((string)$v),'+/','-_'),'='); }
function pageDecodeKey($v){
  if(strpos($v,'k_')!==0){return urldecode($v);}         // tolerate a hand-typed value
  $b=strtr(substr($v,2),'-_','+/'); $p=strlen($b)%4; if($p){$b.=str_repeat('=',4-$p);}
  $out=base64_decode($b,true); return ($out===false)?urldecode($v):$out;
}
```
  The JS side must match: `'k_'+btoa(unescape(encodeURIComponent(val))).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'')` — the `unescape(encodeURIComponent(...))` dance is what makes `btoa` safe for non-ASCII.
- **Or pass the value as a query parameter** (`?v=…`) instead of a path segment — the query string is not re-decoded by the rewrite. Check first that whatever builds the URL (e.g. `wacss.nav`) handles a `?` already being present.

Path segments that are safe by construction — record ids, GUIDs, slugs, list keys, dates — are fine as-is; it's only free text that needs encoding.

### Cross-page includes & shared functions
- `includePage('topnav')` / `includePage('webhooks/add/.../{$id}')` — render another page (with optional passthru segments) inline.
- `loadDBFunctions('functions_common')` (or an array of names) — load another page's helpers into scope. **Convention: put shared helpers in a page like `functions_common` and `loadDBFunctions` it** (commonly done in the template's `functions`).
  - ⚠️ **It loads the `body` field, not `functions`.** The signature is `loadDBFunctions($names,$field='body')` (`php/database.php`). That's why real `functions_common` pages across the PostEdit sites have only a `…_pages.body.N.php` file on disk — the helpers live in **`body`**. Pass the 2nd arg explicitly (`loadDBFunctions('locations','functions')`) if you really want the `functions` field. Writing your helpers into `functions` and calling `loadDBFunctions('x')` silently loads nothing, and every helper is then an undefined-function fatal.
- **A function defined in one `_templates` record's `functions` field is invisible to a page using a *different* template.** Multi-tenant/branding helpers, AJAX-partial helpers, etc. commonly get written once in a site's main template (e.g. `wardLabel()` in a "Main" template) and work fine there — until a raw-output page (webmanifest, robots.txt-style, an AJAX endpoint) that renders through the blank `/t/1/` template calls the same helper and gets a fatal/undefined-function or silent fallback. If a helper is needed by more than one template (or by anything that might render blank/AJAX), it belongs in `functions_common` (loaded by every template that calls `loadDBFunctions('functions_common')`), not in a single template's `functions` field.
- Asset bundles: `minifyCssFile('wacss,bulma')` / `minifyJsFile('wacss,bulma')` return a URL to a combined minified bundle. `wacss` (the framework CSS/JS) is almost always included.
- `<translate>Text</translate>` wraps UI strings for localization; the framework substitutes the translated string.

---

## Form building
Two signatures across the `buildForm*` family:
- Simple: `buildForm{Type}($name, $paramsArray)` — Text, Textarea, Date, Time, Datetime, Hidden, File, Signature, etc.
- Choice: `buildForm{Type}($name, $optsArray, $paramsArray)` where `$optsArray` is a `value=>label` map — Select, MultiSelect, Checkbox, Radio, Combo, ButtonSelect, StarRating.

`$paramsArray` keys: `class`, `style`, `required`, `placeholder`, `value`, `message` (select prompt), `onchange`, `readonly`, `disabled`, `width`, `height`, and for files `path`/`autonumber`. Most common: `buildFormSelect` (~700×), `buildFormText`, `buildFormTextarea`, `buildFormDate`, `buildFormMultiSelect`, `buildFormCheckbox`, `buildFormFile`. (No `buildFormEmail`/`buildFormNumber`/`buildFormSubmit` — submit is a plain `<button type="submit">`.)

### `addEditDBForm($opts)` option keys
- Form-level (`-`): `-table`, `-fields`, `-action`, `-focus`/`-nofocus`, `-order`, `-where`, `-format`, `-formname`, `-hidefields`, `-editfields`, `-preform`/`-postform`, `-pretable`/`-posttable`, `-onsubmit`, `-noguid`. Bare `_id` toggles edit vs insert mode (present = edit).
- Per-field: `fieldname_options => [...]` (richest — keys `inputtype`, `class`, `style`, `displayname`, `required`, `message`, `tvals`, `dvals`, `value`, `values`, `width`, `height`, `-display`, `-format`, `readonly`, `onchange`, `placeholder`), or the shorthands `fieldname_class`, `fieldname_required`, `fieldname_style`, `fieldname_value`, `fieldname_displayname`, `fieldname_readonly`/`fieldname_viewonly`. **That shorthand list is finite — it is NOT a general `fieldname_anyattribute` passthrough.** `addEditDBForm` merges `fieldname_{attr}` only for the list returned by **`getDBFormForcedAtts()`** (`php/database.php`, just above `addEditDBForm`). Anything off the list vanishes with no error. *(Fixed 2026-08-17: the function's two field-render loops each carried their own copy of this list and they had drifted — `fieldname_autofocus`, `_autocomplete`, `_help`, `_text`, `_path`, `_autonumber`, `_data-labelmap`, `_min_displayname`, `_max_displayname`, `_onmousedown` and `_onmouseup` worked in one branch and were silently dropped in the other. Both now call the one function, whose list is the union of the two.)* Two things that DO work generically: `fieldname_data-{anything}` (handled by its own regex pass, ~5568) and `fieldname_options`, which merges arbitrary keys. When in doubt write `'db_name_options'=>array('placeholder'=>'…')` — always correct, no list to check. (`placeholder` itself *is* on both lists, so `'db_name_placeholder'=>'…'` does reach the control; if you see it have no effect, check the field isn't rendering as a `select`, where the attribute means nothing.)
- **`tvals`/`dvals`** = the true-values / display-values for a select/radio/checkbox (newline- or comma-separated, parallel lists). Field metadata is often seeded in the **`_fielddata`** table (`tablename`, `fieldname`, `inputtype`, `tvals`, `dvals`, `displayname`, `required`, `mask`, `defaultval`, `width`).
- **Do NOT re-specify in `fieldname_options` (or `databaseListRecords`) anything already defined in `_fielddata`.** `_fielddata` is the authoritative default source for `inputtype`, `tvals`/`dvals`, `required`, `mask`, `defaultval`, `displayname`, etc. — `addEditDBForm`/`databaseListRecords` read it automatically. Only pass a `*_options` key when the value must **differ** from the `_fielddata` default. If a field's metadata is wrong for *every* page, fix it once in `_fielddata` (which also fixes the WaSQL backend), not per-form.
- The `[fieldname]` bracket placeholder inside a `*_fields` view is replaced with that field's rendered input control.
- **Auto-hidden passthrough — don't hand-roll hidden fields.** Any dashless `$opts` key that is NOT one of the `-fields` (and isn't a `{field}_{option}`/`{field}_options` for a rendered field, a reserved `_`/`-` key, or blank) is emitted **automatically** as a hidden passthrough input so it posts with the form (`addEditDBForm` leftover-params loop, `database.php`). So to inject e.g. `site_id`, just pass `'site_id'=>intval(commonSiteId())` — **do NOT** also append `[site_id]` (or `,site_id`) to `-fields` **nor** set `'site_id_options'=>array('inputtype'=>'hidden')`. That pattern is redundant; the bare dashless value alone becomes the hidden field (numeric/array → `<input type="hidden">`, string → `<textarea>`). Works in edit mode too (stamps the passed value). This is the correct way to scope forms by ward.

### Form processing helpers
- `processFileUploads()` — call in the controller before saving; moves `$_FILES` to disk and populates `$_REQUEST['file_abspath']`.
- `getCSVFileContents($file)` — CSV file → array of record arrays. `arrays2CSV($recs[,'-noheader'=>1])` — inverse. `setFileContents($file,$data)` — write (auto-serializes arrays).
- `verifyForm` is NOT used — validation is `required` attributes plus manual controller checks.

### How `addEditDBForm` saves — the save is GLOBAL
`addEditDBForm` only *renders* the form. On submit it carries hidden `_table` + `_action` fields, and the framework saves the record at **bootstrap** (`index.php`: `if(isset($_REQUEST['_action'])){ processActions(); }`) — **before** the page controller runs and regardless of which page/route the form posts to. Consequences:
- **`-action` can point at ANY route.** The save happens no matter what; the action route's only job is to render the *response* (typically a refreshed list/section). You do NOT need to call `addEditDBForm` again on the receiving page to persist the edit.
- The idiomatic "edit → refresh a section" flow: point `-action` at a route that re-queries and re-renders, and `wacss.ajaxPost` the form into the div you want replaced. Use `-nocache` on that re-query so the just-saved row is included.
- **One form builder can serve multiple host pages** by swapping only `-action`/`-onsubmit` target. Pass a "source" hint (e.g. an extra passthru segment `/addedit/{id}/index`) into the builder and branch:
  ```php
  function fooAddedit($id,$src=''){
    $action="/t/1/portal/foo/list"; $target='portal_content';   // default host
    if(strtolower($src)=='index'){ $action="/t/1/index/foo"; $target='foo'; }  // alt host
    $opts=['-table'=>'foo','-action'=>$action,'-onsubmit'=>"return wacss.ajaxPost(this,'{$target}');", ...];
    if($id>0){$opts['_id']=$id;}
    return addEditDBForm($opts);
  }
  ```

### `addEditDBForm` add-mode gotchas: unset text field defaults to its OWN field name, and the Save button (not the form) sets `_action`
Two related traps hit together when scripting/automating an `addEditDBForm` add (e.g. driving it via CDP instead of a real click), or when a new add-form's defaults look wrong on load:
- **A text field with no explicit value in `$opts` for add-mode (`$id` absent/0) renders with its VALUE defaulting to its own field name** — a field called `name` with no `$opts['name']` set shows/submits the literal string `"name"`, not blank. The working fix already used by `pageSitesAddedit()` (sites page) is to explicitly blank every such field in the add-mode branch: `$opts['name']=''; $opts['label']='';` etc. Forgetting this on a NEW addEditDBForm (e.g. a from-scratch CRUD tab) silently saves garbage literal field-name strings on the first add.
- **The rendered Save button's `onclick` — not `-onsubmit`/`addEditDBForm` itself — sets the hidden `_action` field**: `<button type="submit" onclick="document.{formname}._action.value='Add';">`. `-onsubmit`'s `wacss.ajaxPost(this,'target')` posts whatever `_action` currently holds; a real click always sets it first, but anything that calls `wacss.ajaxPost(document.{formname},...)` directly (skipping the click) submits with `_action` empty and the global-save bootstrap hook silently does nothing — no error, just a 200 response re-rendering the (unchanged) list. When automating a save (tests, seed scripts), set `document.{formname}._action.value='Add';` (or `'Edit'`) immediately before the `ajaxPost` call.

### Bounding a numeric input: `maxlength` is IGNORED on `type="number"`
Neither attribute you'd reach for actually stops the typing on `<input type="number">`: **`maxlength` does not apply to number inputs at all** (the spec only honours it on text/search/url/tel/email/password), and **`max` only marks the field `:invalid`** — it never blocks a keystroke, and outside a submitted `<form>` (i.e. every `onchange="…ajax…"` field) nothing ever *reads* that invalid state. So a box with `min="0" max="9999.99"` still accepts `3313646464646464`, fires `onchange`, and posts it. Same for `pattern` and `step` — form-validation-only, dead markup on a standalone AJAX input.
- **To actually cap entry:** `type="text" inputmode="decimal" maxlength="7"`. `inputmode` keeps the numeric keypad on a phone, and `maxlength` is now honoured as you type. You lose the spinner arrows and `step`, which an inline grid field never wanted anyway.
- **Then re-add server-side what the number type was quietly giving you.** `min="0"` disappears with the type change, so a rule like "an estimate is never negative" has to move into the save path — where it belongs regardless, since the API never went through the input at all. Derive `maxlength` from the column (`strlen` of the column's max value) so the box and the validator can't drift apart.

### `data-*` conditional attributes (show / hide / require / read-only)
A field (or any wrapping element) can react to *other* fields' current values. Put the `data-*if` attribute on the element you want to affect; its value is a **condition string** referring to controls elsewhere in the same form. `wacss.formIsIfTrue(form, condition)` evaluates it. The family:

| attribute | effect when the condition is **true** |
|---|---|
| `data-displayif` | element is **shown** (else `display:none`); fires `data-ondisplay`/`data-onhide` on transitions |
| `data-hideif` | element is **hidden** (the inverse of displayif) |
| `data-readonlyif` | inputs inside get `readonly` (and clicks blocked) |
| `data-requiredif` | inputs inside get `required` |
| `data-blankif` | inputs inside are blanked (value stashed in `data-blankx`, restored when false) |
| `data-classif="cls:condition"` | toggles CSS class `cls` (first `:`-segment is the class, the rest is the condition) |

**Keeping a grid/flex layout:** a shown element gets `style.display='initial'` (= `inline`), which flattens a grid or flex box. Add `data-display="grid"` (or `flex`) next to `data-displayif`/`data-hideif` so that value is restored instead.

**Condition grammar** (`wacss.formIsIfTrue`):
- `field` — bare name, true when that control has a **non-empty value** (a "0" counts as present — it has length).
- `field:value` — true when the control's value **==** `value`.
- `field:a,b,c` — comma-separated list = **OR** (true if the value matches any).
- Combine multiple clauses with ` and ` / ` && ` (all must hold) **or** ` or ` / ` || ` (any). Don't mix and/or in one string.
- The referenced control must **exist in the form** and be literally named `field` (matched by `[name="field"]`, `[name="field[]"]`, or `[id="field"]`). Selects use the selected option's value; checkboxes/radios use checked values. If the named control is absent the clause is simply skipped (contributes nothing) — a frequent cause of "my condition never fires".
  - **Plain field:** for a normal field named `mood`, use `data-displayif="mood:curious"` — NOT `data>mood`.
  - **Nested JSON field (`scope>field`):** the `>` addresses an attribute *inside* a JSON field, because `addEditDBForm` names such inputs `scope>attr`. `data-displayif="data>send_email:Y"` needs an actual JSON field named `data` with sub-attribute `send_email`. For a flat field use the bare name.

**When conditions are evaluated (timing):**
- **On change** — the form must call `wacss.formChanged(this,event)` from its `onchange` (`addEditDBForm` wires this automatically; hand-built forms need `onchange="wacss.formChanged(this,event);"` or the fields never react to edits).
- **On load** — `wacss.initFormConditionals()` runs one `formChanged` pass per form so the **initial** state is correct without touching anything. It is invoked from `wacss.init()` (full-page forms) and from the end of `wacss.initWacssEdit()` (which is the `data-onload` handler on `addEditDBForm` output, so AJAX-inserted forms — e.g. a centerpop edit — get it too). The on-load pass passes no event, so it never flags the form/centerpop as "changed".
  - This is what makes the **`data-hideif="_id"` idiom** work: `addEditDBForm` emits a hidden `_id` field that is populated on **edit** and empty on **add**, so `data-hideif="_id"` hides a field (e.g. an auto-assigned `site_id`) on the edit form yet shows it when adding — correctly, right on load.
  - ⚠️ Historically these only toggled on the *first change*; if you're on a site whose `wacss.js`/`wacss.min.js` predates `initFormConditionals`, the initial state won't apply until the user edits a field — rebuild/redeploy the bundle to pick up the on-load behavior.
- `data-confirm` (confirm dialog), `data-format` (input formatting), `data-required` (conditional required), `data-toggle`/`data-target`, `data-tab`, `data-tip`/`data-tooltip`.
- **`data-tab` groups** (since 2026-11-09, bug #73): `data-tab="1"` (any number) clears the active class among the clicked tab's siblings only. A **name**, `data-tab="mainmenu"`, makes every `[data-tab="mainmenu"]` on the page one group, so tabs spread over several menu boxes leave only one active. Bulma `is-active` is kept.
- **Every `data-*` on a `wacss.nav` anchor is also sent as a request param** (along with the parent `tr`/`td`/`li`/`ul` datasets) — including `data-tab`, `data-div` and `data-nav`. So don't name your own routing param `tab` (it arrives as `tab=1`); use e.g. `data-view` (the admin User Log viewer does).
- **Reserved-word column names** (since 2026-11-09, bug #2): on MySQL, `getDBRecord(s)`/`getDBCount`/`addDBRecord`/`editDBRecord` backtick-quote real columns, so a column named `cursor`/`rank`/`order` works. Raw SQL (`-query`, `-where`, `-order`, `executeSQL`) is passed through as written — quote it yourself.
- **Cron/CLI without a `localhost` host** (since 2026-11-09, bug #80): `config.php` falls back to the first host with a `dbname` (prefers `cron="1"`) on the command line instead of aborting.
- **HTTP helpers' connect timeout** (since 2026-11-09, bug #78): `postURL`/`postBody`/`getRemoteFile`/`getRemoteImage`/`getRemoteFileInfo` default to a 30s cURL **connect** timeout (`$CONFIG['curl_connect_timeout']` overrides; per-call `-timeout_connect` wins). Total `-timeout` defaults are unchanged.
- **`w_min` bundle URLs carry `?v=<token>`** (since 2026-11-09, bug #77): the token changes whenever a `_pages`/`_templates` record is saved (PostEdit too) or `?_menu=clearmin` runs, so css/js edits show without disabling the browser cache.
- **Charts in AJAX content** (since 2026-11-09, bug #72): `wacss.ajaxProcessResponse` destroys charts whose canvas left the page, then builds any unbuilt `chartjs` div in the new content after its `data-onload`s run. A fragment no longer needs its own `data-onload="wacss.initChartJs()"`, but it still works (the second pass is the update path). Sites on an older `wacss.min.js` still need it.

---

## Section-refresh pattern
To make a page section independently reloadable (e.g. after an inline edit), factor its markup into a **standalone `<view:section_name>` block** and render it two ways:
- **Full page:** inside the section wrapper, `<section id="thething"><?=renderView('section_name',$data,'var');?></section>`.
- **AJAX partial:** add a `PASSTHRU` case that re-fetches the data and `setView('section_name',1)` (the `1` clears other views so only the section renders inside the blank `/t/1/` template), then `return;`.
- **Refresh trigger:** any `wacss.nav`/`wacss.ajaxPost` to `/t/1/{page}/{that_action}` with `data-div` / target = the section wrapper's `id`. The section's `id` and the target div are the same thing — the AJAX response replaces the wrapper's inner HTML.
```php
// controller
case 'calendar':
    $events=indexUpcomingEvents();   // re-query (use -nocache)
    setView('calendar_section',1);
    return;
break;
```
```html
<!-- body: full-page render -->
<section id="calendar" class="section"><?=renderView('calendar_section',$events,'events');?></section>
<!-- body: the reusable block -->
<view:calendar_section> ... <?=renderEach('event_card',$events,'event');?> ... </view:calendar_section>
```
Combined with the global-save behavior above, an edit form whose `-action` is `/t/1/index/calendar` and whose `ajaxPost` target is `calendar` will save, then drop the freshly-rendered section back into `#calendar`.
- **Close the launching modal on success via `data-onload` on the reloaded partial.** When the form was opened in the `centerpop` modal, put `data-onload="wacss.centerpopClose();"` on the section's root element. `data-onload` runs after the AJAX content is injected, so on a *successful* save the fresh section re-renders (closing the modal); if the save fails the form re-renders instead (modal stays open). This beats calling close in the form's `onsubmit`, which would close the modal before knowing the result.
  - **Rule of thumb: put `data-onload="wacss.centerpopClose();"` on the POST-SUBMIT refresh response** — the section/grid the form reloads into (`ajaxPost` target) — **NOT on the form's own open-response.** ⚠️ If you put it on the add/edit form's own root, the modal closes itself the instant it opens. `wacss.centerpopClose()` is a safe no-op when no centerpop is open, so the same refreshed section can carry this attribute and be reused for non-modal refreshes (tab switch, delete) without harm.
  - **Point the form's `ajaxPost` target at the *scoped inner* refresh div, NOT the whole tab container.** If a list/section's CSS/JS is scoped to a wrapper id (e.g. `#thing_list .foo{...}`) and you refresh by replacing the *outer* container, the re-rendered markup lands **outside** that id, so scoped rules stop applying (symptom: action icons collapsed, a sticky table lost stickiness after edit-submit). Target the inner scoped div (`wacss.ajaxPost(this,'thing_list')`) to keep scoped CSS working and preserve sibling controls.

### Kill the refresh flicker: point `setprocessing` at the button, not the section
**By default `wacss.ajaxGet(url,div)` replaces the TARGET div's markup with the spinner** (`params.setprocessing === undefined` → `responseObj.div.innerHTML = wacss.processing`, `wacss.js`). So a "Refresh" button over a list blanks the list you were reading and flicks it back — pure flicker on a fast response, and worse if the list is tall enough to move the page. Never hand-roll a skeleton into the target either; that is the same flicker with extra markup.

**Give the trigger an `id` and name it in `setprocessing`:**
```html
<button class="button is-small" type="button" id="refresh_assigned"
	onclick="pageRefreshPanel('assigned');">Refresh</button>
```
```js
// the spinner runs INSIDE the button; the panel keeps its content until the new content lands
wacss.ajaxGet('/t/1/index/panel/assigned', 'panel_assigned', {setprocessing:'refresh_assigned'});
```
`wacss` stashes that element's markup in `el.previous`, swaps in the spinner, and restores it when the response arrives — so the button reads as busy and re-enables itself with no extra code.

Three values, three meanings:

| `setprocessing` | Effect | Use for |
| --- | --- | --- |
| *(omitted)* | spinner replaces the **target div's** content | a target that is empty anyway, or a genuinely slow first load |
| `'<elementId>'` | spinner replaces **that element's** content, restored on return | any user-clicked refresh/submit — the button, a toolbar, a card header |
| `0` | **no spinner anywhere** | a refresh the user did not ask for (a stat row re-read after a write) — otherwise the numbers flash away under them |

Also accepts the aliases `centerpop_processing` / `centerpop1_processing` … which map to the matching `wacss_centerpop*_processing` ids. On a **form**, the same thing is read off the form itself — `data-setprocessing="<elementId>"` (or a hidden input named `setprocessing`) — so `wacss.ajaxPost` can show the spinner in the Save button rather than wiping the grid it is about to refresh.

### Prefer `data-onload` on a rendered element over `buildOnLoad()`
**When an element is already being drawn, attach load-time JS as a `data-onload` attribute on that element instead of emitting a separate `<?=buildOnLoad("…");?>` script block.** `data-onload` runs after the element (including AJAX-injected content) is inserted, keeps the behavior co-located with the markup it acts on, and avoids a stray trailing script island. Use `this` inside the attribute to reference the element itself.
```html
<!-- preferred: behavior lives on the form being drawn -->
<form name="jiraform" data-onload="wacss.initTabs();if(this.comment){this.comment.focus();}" …>…</form>
<!-- avoid: a separate script island doing the same thing -->
<form name="jiraform" …>…</form>
<?=buildOnLoad("wacss.initTabs();document.jiraform.comment.focus();");?>
```
Reserve `buildOnLoad()` for load-time JS that isn't tied to a specific element you're rendering (e.g. a one-off `window.history.pushState(...)`, or initializing something global). If the natural host element doesn't exist yet, add a minimal wrapper `<div data-onload="…">` rather than a bare script block.

**`data-onload` string gotchas (`wacss.initOnloads`):** the attribute value is split on `;` and each piece is run as `new Function(piece)`, after a literal **`replaceAll('this', <a document.querySelector for this element>)`**. So:
- `this` resolves to the element — `this.dataset.foo`, `this.value`, `this.closest('tr')` all work.
- But `replaceAll` is dumb string replacement: any other occurrence of the substring `this` (e.g. a word like `"this ward"` in a message) gets mangled. **Never inline user/parametrized text into the onload string** — put it in a sibling attribute and read it via `this.dataset.*`.
- No `;` inside a single call's arguments (it's a statement separator here).
- Runs once per element — `initOnloads` stamps `data-onload-ex` and skips stamped nodes; freshly AJAX-injected nodes have none, so they fire.

**Firing a toast (or any one-shot JS) from AJAX-swapped content:** an inline `<script>` in `wacss.nav`/`ajaxGet`/`ajaxPost` HTML never runs (see core gotcha #14), but `initOnloads` runs after every injection. Return a hidden marker node whose message travels in an attribute:
```php
return $freshCellHtml.'<span hidden data-onload="wacss.toast(this.dataset.msg)" data-msg="'.encodeHtml($msg).'"></span>';
```
This is how a click-to-toggle grid cell (`data-div` = the cell's own `<span id>`, route flips the column and returns the new pill) shows "Enabled/Disabled" feedback — see the byuward `/sites` `toggle` route.

## Read-only detail popup (centerpop)
To let a value/row **open a modal showing more detail** (a drill-down list, a query result, a record's full data) — no form, just display — pair a `wacss.nav` link with the self-creating `centerpop` div and an AJAX partial that renders a functions-built HTML string. This is the read-only sibling of the CRUD-tab pattern (which puts a *form* in the centerpop).
- **Link:** `data-nav="/t/1/{page}/{action}"` + `data-div="centerpop"` + `onclick="return wacss.nav(this);"`. Add **`data-title="…"`** — `wacss.nav` reads it off the anchor and passes it to `wacss.createCenterpop` as the modal's title bar (⚠️ it is not optional: leave it off and the title bar literally reads **"undefined"** — so any view that repeats a centerpop link, e.g. every row/cell of a `renderEach` table, needs it on each copy); the modal self-provides its ✕ close, so a pure viewer needs **no** `centerpopClose` wiring (that's only for closing after a successful *form* submit — see Section-refresh).
- **⚠️ Titling the modal a FORM posts into is a different attribute — `data-title` on the `<form>`.** `wacss.ajaxPost(frm,'centerpop')` resolves the title as `frm.title.value || frm.dataset.title || 'Information'`, so a form whose response opens/replaces the centerpop needs **`data-title="…"` on the `<form>` tag** (or a field literally named `title`). A hidden **`cp_title`** field does nothing here — that's the *legacy* `ajaxSubmitForm`/`form.js` mechanism (`theform.cp_title.value`), and mixing them up silently leaves the modal titled **"Information"**.
- **Controller:** one PASSTHRU case per popup → `setView('pop_x',1); return;` (the blank `/t/1/` template makes it chrome-less).
- **Body:** a `<view:pop_x>` block that just echoes a **functions** helper returning the HTML string. Build the table/markup in the model so the view has no brace-spanning `<?php ?>` islands (CLAUDE.md gotcha #1). The helper is where the query lives — `dbQueryResults('conn',$sql)` for a named connection, `getDBRecords(...)` for the site DB — and it returns an error/empty-state notification string when there are no rows.
- **Make the trigger conditional:** only wrap the value in the link when there's something to show (e.g. count > 0); otherwise render the plain value with no link.
```php
// functions: a reusable link helper + a conditional trigger
function xPopLink($nav,$title,$label){
  return '<a href="#" data-nav="'.$nav.'" data-div="centerpop" data-title="'.encodeHtml($title).'"'
    .' onclick="return wacss.nav(this);">'.$label.'</a>';
}
$locksVal = $n>0 ? xPopLink('/t/1/index/pglocks','Sessions Waiting on Locks',$n) : $n; // link only when non-zero
// controller:  case 'pglocks': setView('pop_pglocks',1); return;
// body:        <view:pop_pglocks><?=xLocksHtml();?></view:pop_pglocks>   (xLocksHtml() runs the query, returns a table string)
```

---

## CRUD-tab pattern
The **preferred structure for any admin/config screen that manages one or more tables in tabs** (list rows, click to add/edit in a modal, save-and-refresh). Keeps the controller a pure router and puts each table's list/form in its own named views + functions. Build every new such tab this way.

**Controller = generic router by view name** (each route just `setView`s a block and `return`s):
```php
switch(strtolower($PASSTHRU[0])){
  case 'locations': case 'ou': case 'emails': case 'groups':   // one case per tab
    switch(strtolower($PASSTHRU[1])){
      case 'list':    setView("{$PASSTHRU[0]}_{$PASSTHRU[1]}",1); return;   // {tab}_list
      case 'addedit': $id=(integer)$PASSTHRU[2];
                      setView("{$PASSTHRU[0]}_{$PASSTHRU[1]}",1); return;   // {tab}_addedit
    }
    setView($PASSTHRU[0],1); return;                                       // {tab} (list wrapper)
  default: setView('default'); break;                                     // full page
}
```

**Functions = per-tab trio** (`functions` field): `manage{Tab}List()` → `databaseListRecords`, optional `manage{Tab}ListExtra()` → a `-results_eval` that builds friendly/combined display columns, and `manage{Tab}Addedit($id)` → `addEditDBForm`. The **whole row** opens the edit modal, and search/paging + the add/edit submit all target the inner `{tab}_list` div:
```php
function manageThingsList(){
  return databaseListRecords(array(
    '-table'=>'st_things','-tableclass'=>'table bordered striped is-hoverable',
    '-listfields'=>'_id,active,mapfield,label',      // computed cols allowed (built in ListExtra)
    '-results_eval'=>'manageThingsListExtra',
    '-nocache'=>1,'active_checkmark'=>1,'-order'=>'is_default desc,name',
    '-action'=>'/t/1/manage/things/list',            // search/paging posts here...
    '-onsubmit'=>"return wacss.pagingSubmit(this,'things_list');",   // ...and refreshes the div
    '-tr_data-nav'=>"/t/1/manage/things/addedit/%_id%",             // whole-row → centerpop edit
    '-tr_data-div'=>'centerpop','-tr_onclick'=>"return wacss.nav(this);",
    '-tr_data-title'=>"Edit Thing %_id%"
  ));
}
function manageThingsAddedit($id=0){
  $opts=array('-table'=>'st_things','-style_all'=>'width:100%',
    '-action'=>'/t/1/manage/things/list',                          // save → re-render the list
    '-onsubmit'=>"return wacss.ajaxPost(this,'things_list');",
    '-fields'=>getView('things_addedit_fields'),                   // layout view (see getView gotcha)
    'active_options'=>array('inputtype'=>'checkbox','tvals'=>1,'dvals'=>'&nbsp;'));
  if($id>0){$opts['_id']=$id;}
  return addEditDBForm($opts);
}
```

**Views = four named blocks per tab** (`body` field):
```html
<view:things>                                        <!-- list wrapper: New button + list div -->
  <div class="align-right"><a class="button is-info is-outlined is-small" href="#"
    data-nav="/t/1/manage/things/addedit/0" data-div="centerpop" data-title="Add Thing"
    onclick="return wacss.nav(this);"><span class="icon-plus right5"></span> New Thing</a></div>
  <div id="things_list"><?=manageThingsList();?></div>
</view:things>
<view:things_list><div data-onload="wacss.centerpopClose();"><?=manageThingsList();?></div></view:things_list>
<view:things_addedit><?=manageThingsAddedit($id);?></view:things_addedit>
<view:things_addedit_fields> ...layout with [field] placeholders, root has data-onload="wacss.centerpopCenter();"... </view:things_addedit_fields>
```
Why it composes: the add/edit form posts to `/t/1/manage/things/list`, so the **global save** fires and the response re-renders `{tab}_list` into `#things_list`; because that list view's root carries `data-onload="wacss.centerpopClose();"`, a **successful** save closes the modal while a validation failure re-renders the form inside the still-open centerpop. The full page's `#manage_content` starts on the first tab with `<?=renderView('things');?>`. Tabs are `wacss.nav` + `data-tab="1"` anchors. **Do not** reintroduce a single shared `panel`/`form` view or per-cell `_onclick` edit handlers — the per-tab views + whole-row `-tr_data-nav` are the pattern.

---

## File upload processing (resize / convert / maxkb / reencode)
`commonProcessFileActions($name,$afile)` in `php/common.php` runs on every upload and chains four independent, opt-in steps in this order: **process → convert → resize → maxkb → reencode**. Each step reads its trigger from (in priority order) `$_REQUEST['{fieldname}_{step}']`, then `$_REQUEST['data-{step}']`, then `$CONFIG['{step}']` — so a form field can override a site-wide default set in `config.xml`. Every step that fires overwrites `$afile`/`$_REQUEST['{name}_size']`/`_abspath` and deletes the prior intermediate file.

- **`convert`** — format conversion via ImageMagick `convert`, e.g. `data-convert="heic-jpg,bmp-jpg"` (comma list of `from-to` pairs). This is generic — **`jpg-webp`/`png-webp` already works** with no extra code, as long as the server's ImageMagick was built with the WebP delegate (`convert -list format | grep -i webp`).
- **`resize`** — dimension-only, via `convert -thumbnail`, e.g. `data-resize="1920x1920>"`. Does **not** control file size — a correctly-dimensioned photo can still be several hundred KB.
- **`maxkb`** — targets a **byte-size budget** for lossy formats, e.g. `data-maxkb="300"` → ≤300KB. Only applies when the current file (after any resize/convert already ran) is `jpg`/`jpeg` or `webp`; other formats are left untouched with `{name}_maxkb_applied` set to an explanatory string instead of a command result. Implementation is ImageMagick's quality-search defines rather than a fixed `-quality` guess:
  - JPEG: `-define jpeg:extent=300kb`
  - WebP: `-define webp:target-size=307200` (bytes, not KB)
  Both make `convert` iterate quality settings until the encode fits the budget, so you get the best quality achievable for that size rather than an arbitrary fixed compression level. PNG has no lossy quality knob, so there's no equivalent — convert to `webp` first if a PNG needs a byte-size cap.
- **`reencode`** — audio/video via `ffmpeg`, e.g. `data-reencode="wav-mp3"`.

**Upload security rules (bug #98/#99, fixed 2026-11-28).** `processFileUploads()` runs **before login** on any multipart request with `_table`+`_action` (or `_dir`+`_menu`), so everything a request can set is treated as hostile:
- **Refused file types.** A file is not saved (`$_REQUEST['{field}_error']` explains why) when **any** dot-part of its name is a script, server-config or executable type: `php`/`phtml`/`phar`/`php3-8`/`pht`/`phps`, `shtml`, `cgi`/`pl`/`py`/`rb`/`sh`, `asp(x)`/`jsp`/`cfm`, `htaccess`/`ini`, `exe`/`bat`/`ps1`/`dll`/`jar`... It also refuses dot-files such as `.htaccess` and `.user.ini`. `x.php.jpg` and chunked `x.php.chunk1` are refused too. Re-allow specific types per site with `<upload_allow_extensions>exe,msi</upload_allow_extensions>` in config.xml (`commonUploadDangerousExtensions()` holds the list). **HTML and SVG are still allowed**; they can carry script, so serve user uploads from a folder that isn't trusted, or check them yourself.
- **File name.** The name is reduced to a plain base name (`commonUploadSafeName()`), so `X-Blob-Name`, `{field}_rename` and the client file name can't move the file into another folder.
- **Folder.**
  - `{field}_path` / `_path` must be a path under the document root (`commonUploadSafeRelPath()`): relative or `/`-rooted, with no `..` and no drive letter. `wasql_temp_path` still works.
  - `_dir` (base64 absolute folder, used by the file manager) is **admin-only**; for anyone else it's ignored and the file goes to `/uploads`.
  - New folders are created `0775`.
- **`process` callback.** `{field}_process` / `data-process` from a request is honoured only for admins or when the function is listed in `<file_process_allowed>fn1,fn2</file_process_allowed>` in config.xml. `$CONFIG['file_process']` itself still works.
- **convert / resize / maxkb / reencode** values are validated before they reach the shell (`from-to` pairs must be `[a-z0-9]`; resize must be an ImageMagick geometry like `1920x1920>`; maxkb must be digits; a convert target can't be a refused type), and file paths are passed through `escapeshellarg()`.

**SEO-driven web images:** to land an upload under a KB budget as WebP, combine resize + convert + maxkb on the field: `data-resize="1920x1920>" data-convert="jpg-webp,png-webp" data-maxkb="300"` — dimensions first, then format, then the byte-size search runs last against the already-converted file.

---

## Sending a file to the browser — and the PDF question (verified 2026-09)
**`pushData($data,$ext,$name)`** (`php/common.php`) is the normal way a page hands the user a file: it sets `Content-Disposition: attachment`, `Content-Length`, and **exits**. Two limits decide whether you can use it:
- *(Fixed 2026-10-15, bug #56.)* It used to send **`Content-Type: text/{$ext}`** for everything (`text/pdf`) and left the framework's output buffers open, so a stray byte could corrupt binary. Text extensions (`txt csv tsv html xml json css js log sql`) still get `text/{ext}`; anything else gets its real MIME type via `getFileContentType()`, and buffers are cleared first. On an older core, copy `pushFile()`'s header/ob handling below.

For anything binary, copy what core's own **`pushFile()`** does — `while(ob_get_level()){ob_end_clean();}` first, then `header('Content-Type: application/pdf')` + `Content-Disposition` + `Content-Length`, `echo`, `exit`. `pushFile($path)` itself is the right call when the bytes are already a file on disk.

**⚠️ There is no PDF engine in a stock WaSQL install.** `php/extras/tcpdf.php` reads like one — it exposes `tcpdfHTML($html,$params)` and `tcpdfXML()` — but it is only a **wrapper**: TCPDF is GNU-licensed and is deliberately *not* shipped, so the file `abort()`s with "you need to download it yourself and add the tcpdf folder to extras" unless `php/extras/tcpdf/` exists. Check before designing around it (`ls -d php/extras/tcpdf` on the target host, not on your dev box), and note `tcpdfHTML()` ends with `Output($filename,'I')` — **inline, not a download**; pass the HTML to your own `Output(...,'D')` call if you need a save dialog. `php/extras/pdf/` is unrelated — it holds `class.pdf2text.php`, which reads PDFs.
- Adding the library is a change to the **shared `php/extras` tree every WaSQL site inherits**, so it is the framework developer's deliberate call — not something a site feature should quietly assume. Same for `wkhtmltopdf` or a headless Chrome on the server.
- **For a report somebody has to hand over, print CSS is usually the better answer anyway** and needs nothing installed: the page is the document, and *Save as PDF* in the browser's print dialog produces the file. What makes the saved copy readable:
  - `@page{size:letter landscape;margin:12mm;}` — wide tables do not fit portrait.
  - **`thead{display:table-header-group;}`** — this is the one that matters: it repeats the column headings on every printed page. Without it page 3 of a table is unlabelled columns.
  - `tr{break-inside:avoid;page-break-inside:avoid;}` so no row is split down the middle, and `break-after:avoid` on headings so none is orphaned above its table.
  - **`.ad-tablewrap{overflow:visible !important;}`** (whatever the site's scroll wrapper is) — an `overflow-x:auto` container that scrolls on screen **clips** the right-hand columns off the paper.
  - `print-color-adjust:exact` to keep zebra striping and coloured tags, and tell the user to tick *Background graphics* — the browser default drops both.
  - A template-wide `@media print{.ad-card{break-inside:avoid;}}` is right for a dashboard card and **wrong for a long table**: override it to `auto` for the report, or the browser either overflows the page or ignores you.
  - Hide the app around it (`.ad-topbar`,`.ad-nav`,`.ad-footer`,`.button`) and give the document a print-only covering note — the reader has never seen the application.
- **⚠️ A page's `css`/`js` edit made outside the admin form leaves `_pages.css_min`/`js_min` stale.** Those columns are regenerated only on the `$_REQUEST` save path in `php/common.php` (~23603, ~24028), and the minify bundle is keyed on `page_id`, not on the content — so a PostEdit-synced stylesheet change serves the *old* bundle. Bust it with **`?_menu=clearmin`** and reload with the cache disabled.

---

## Core helper traps (verified)
- **A `functions_*` page (loaded by `loadDBFunctions`) silently defines NOTHING if ANY line of the field starts with `python`, `py`, `perl`, `pl`, `ruby`, `rb`, `vbscript`, `vbs`, `bash`, `sh`, `node`, `nodejs` or `lua` followed by a space/newline (case-insensitive, at column 0).** `commonIncludeFunctionCode()` (common.php ~19579) tests each `<?...?>` island with `/^(python|py|...)[ 
]+(.+)/ism` - the `m` flag makes `^` match at every line, so a line like `Python 3.8+ required` inside a nowdoc/heredoc (an embedded script, README, docstring) makes the whole PHP island run as that language and the PHP functions are never defined: no error, just `Call to undefined function ...` later. Reword the line or indent it. (Hit 2026-11-23 embedding a Python player in Tellie's `functions_mic`; `smartmic/build_tellie.py` now refuses to build such a page.)
- **Joining/comparing a custom table's text column to `_users.username` can fail with "Illegal mix of collations (utf8mb4_0900_ai_ci,IMPLICIT) and (utf8mb4_unicode_ci,IMPLICIT)".** On a MySQL 8 install the system `_users` table is `utf8mb4_0900_ai_ci`, while tables you create yourself with `COLLATE utf8mb4_unicode_ci` are not, so `JOIN _users u ON u.username=m.username` or `... NOT IN(SELECT username ...)` blows up. Add `COLLATE utf8mb4_unicode_ci` to the `_users` side (`u.username COLLATE utf8mb4_unicode_ci = m.username`). A failed `executeSQL` returns an error STRING that is easy to ignore, so the usual symptom is "the migration silently did nothing".
- **A `<view:>` selected with plain `setView('x')` is ADDED to `default`, not swapped in.** For a controller that picks one result view per branch (confirm/sent/error screens), use `setView('x',1)` or the `default` view renders above it.
- **`userSetCookie($rec)` BLANKS the new account's password when you call it from a custom signup.** It tests the *global* `$USER['password']` (user.php ~1209), and during signup `$USER` is still the anonymous visitor, so it writes `userEncryptPW('')` (the 4-character `~!^-`) over the row you just inserted. The account then can never log in again (the session works, so it looks fine until the visitor leaves). Core's own login avoids it by setting `$USER=$rec;` first. Fix: `global $USER; $USER=$rec; userSetCookie($rec);` (same in a password-reset that signs the user in). Check any existing site: `SELECT COUNT(*) FROM _users WHERE LENGTH(password)=4`. Also hash with `userEncryptPW(addslashes($pass))`, because core's login compares against `userEncryptPW(addslashes($typed))` and a password containing `'`, `"` or `\` would otherwise never match.
- **`addDBRecord` rejects a PHP `null` for numeric columns** ("Datatype Mismatch: numeric field ... requires a numeric value") but accepts the string `'NULL'`; for a nullable varchar a PHP `null` is stored as `''`, which breaks a UNIQUE key (use `'NULL'` there too). `editDBRecord` accepts `'NULL'` as well.
- **`pushData($data,'csv',$name)` takes the CSV as a STRING**, not an array of rows. Build it with `fputcsv` into `php://temp` first.
- **`arrays2CSV($recs)` rewrites every header**: it lower-cases it and turns spaces into underscores (`Account Status` becomes `account_status`). To keep human or spreadsheet column names, map each key to itself: `arrays2CSV($rows,['-fieldmap'=>array_combine(array_keys($rows[0]),array_keys($rows[0]))])`.
- **`renderViewIf($cond,...)` with an ARRAY as the first argument means "map of condition => view"**, not "is this array non-empty". Pass `is_array($x)?1:0` / `count($x)?1:0`.
- **PHP close-tag truncation / unclosed-final-block — full mechanism in CLAUDE.md gotchas #2b/#2d** (truncation on any literal close tag incl. in strings/`//` comments; an unclosed final `<?php` gets echoed as literal text with no PHP error). Not covered there: **a `/* … */` BLOCK comment is safe** — the PHP lexer ignores a close tag inside one, which is why `@usage <?=pageFooBar($x);?>` lines in PHPDoc blocks are fine as-is; don't "fix" those. Copy-paste-safe XML declaration: `'<'.'?xml encoding="UTF-8" ?'.'>'`.
- **`verboseTime()` returns a TRAILING SPACE.** Harmless where HTML collapses whitespace (`verboseTime($s).' ago'`), but visible the moment punctuation follows — `'every '.verboseTime($s).'.'` renders `every 21 days .` — and it doubles up inside a `title`/`alt` attribute, where whitespace is *not* collapsed. `trim(verboseTime($s))` whenever you concatenate punctuation or build an attribute.
- **FIXED 2026-08-17 in core — `verboseTime($secs,1)` (notate mode) mis-rendered every unit boundary.** It is the ready-made `hh:mm:ss` formatter (`7`→`00:00:07`, `892`→`00:14:52`), but the internal comparisons were `>` where they should be `>=` (`php/common.php` ~26389-26409), so a value sitting exactly on a boundary stayed in the smaller unit: **`60`→`00:00:60`**, **`3600`→`00:60:00`**, **`86400`→`24:00:00`** instead of `1d 00:00:00`. All five comparisons are now `>=` (verified: `60`→`00:01:00`, `3600`→`01:00:00`, `86400`→`1d 00:00:00`). The same edit initialises `$months` — the notate branch's `if($months)` raised `Undefined variable $months` on PHP 8 for every duration under a month — and switches the verbose branch's `if(isset($months))` to `if($months)` so short durations don't start printing `0 months`. On a core older than that date, format durations yourself when the boundary matters: `sprintf('%02d:%02d:%02d',intval($s/3600),intval(($s%3600)/60),$s%60)`. That local form is still what you want when hours should **accumulate** (`25:00:00`) rather than roll into `1d 01:00:00` mid-column.
- **`wacss` is a `let`-scoped global, not a property of `window`.** `window.wacss` is `undefined` while the bare identifier `wacss` resolves normally — so inline `onclick="wacss.ajaxPost(...)"` works fine, but probing from the console or CDP `Runtime.evaluate` with `typeof (window.wacss||{}).ajaxPost` reports `undefined` and makes you think the method doesn't exist on that site's build. Probe with the **bare name** (`typeof wacss.ajaxPost`) or `Object.keys(wacss)`.
- **Don't trust a clicked submit button's `name`/`value` to reach the server** when the form is posted by `wacss.ajaxPost`/`ajaxSubmitForm` — whether the activating button is serialised depends on the serialiser. For a form with two actions (Save / Reset-to-default), use `type="button"` handlers that set a **hidden input** and then post, rather than two named submit buttons.
- **Hand-rolled HTML5 drag-and-drop: bind the handlers by DELEGATION, never as inline `ondragstart`/`ondrop` attributes.** The drag source is whichever descendant the user actually grabbed, and `<a href>` / `<img>` are **natively draggable** — so grabbing a card's title link starts a *link* drag whose `dragstart` fires on the anchor. An `ondragstart` on the card element never runs, your drag-id stays 0, and the drop silently bails: the lane highlights (that's just `dragover`), the card snaps back, and **no request is ever sent**, so there's no error anywhere to find. Fix: `document.addEventListener('dragstart', …)` + `e.target.closest('.card')`, and put `draggable="false"` on inner links. Delegation also survives the AJAX refresh that replaces the list.
  - **Testing this needs a *real* drag.** Calling `myDragStart(fakeEvent, el)` / `myDrop(fakeEvent, col)` directly passes happily while the feature is broken in the browser, because it skips the part that's actually wrong (which element becomes the drag source). Drive it over CDP instead: `Input.setInterceptDrags{enabled:true}`, `Input.dispatchMouseEvent` mousePressed + two mouseMoved to start the drag, catch the `Input.dragIntercepted` event for its `data`, then `Input.dispatchDragEvent` dragEnter/dragOver/drop at the target. Both the source and target must be **inside the viewport** — emulate a tall enough window or the press never starts a drag.
- **`truncateWords($str,$maxlen)`'s 2nd arg is a MAX CHARACTER count, not a word count** (despite the name — it just avoids cutting mid-word). `truncateWords($summary,6)` fits no whole word and returns an **empty string**, which looks like a missing value rather than a truncation bug. Pass a character budget (`truncateWords($summary,40)`).
  - *(Fixed 2026-10-15, bug #57.)* The 3rd arg (`$dots`) used to append `...` UNCONDITIONALLY, so `truncateWords('Engineering home',40,1)` grew a false ellipsis. It now appends only when the text was actually cut. On an older core, guard it yourself: `if(commonStrlen($s)<=$max){return $s;} return truncateWords($s,$max).'…';`
- **`loadDBFunctions($name)` loads the page's `body` field, not `functions`** — see *Cross-page includes & shared functions* above. Helpers written into `functions` are silently never loaded.
- **A centerpop with no title used to read "undefined" in its header (fixed 2026-10-15, bug #58).** `wacss.createCenterpop()` now defaults a missing title to `'Information'` (needs `wacss.min.js` re-minified). Still pass a real title — `wacss.ajaxGet(url,'centerpop',{title:'New sprint'})` or `data-title` on a `wacss.nav` link — since 'Information' is only a fallback; and drop any duplicate heading from the partial you inject. `wacss.ajaxPost` falls back to the form's `data-title`.
- **`setView('partial',1)` on a page whose body has no `<view:partial>` renders an EMPTY STRING — silently.** No warning, no error, HTTP 200. The AJAX target div is simply blanked, which reads as "the action deleted my content" or "the server returned nothing". Easy to hit when you add AJAX routes to a page that previously only had full-page views. If an AJAX route comes back empty, check the **body has the view you selected** before debugging the controller or the SQL.
- **A page's own `functions` field is in scope for THAT PAGE ONLY.** The moment a second page needs a helper it must move to the shared `functions_common`-style page — and be **deleted from the original**, or the page that loads both fatals on `Cannot redeclare`. Worth knowing because of how the failure presents: the fatal usually happens inside an **AJAX partial**, so it never reaches the browser as a visible error page — `wacss` injects the `PHP Uncaught Error` block straight into your target div, which typically reads as "the feature silently did nothing" or "my list disappeared". When an AJAX action mysteriously blanks its target, dump that div's `innerHTML` before theorising.
- **A bare top-level `function name(){…}` in a page's `body`/`controller` used to ALWAYS fatal with "Cannot redeclare" — fixed in core 2026-11-06 (bug #49).** `evalPHP()` used to run each `<?php ?>` block twice: a `return true;` dry run, then the real `eval()`. PHP hoists an unconditional top-level function/class declaration at compile time, so the dry run declared it and the real run collided. The dry run is gone. It never caught anything anyway: a syntax error throws `ParseError` at compile time either way, and `wasqlErrorHandler` kept `error_get_last()` empty. Each block is now eval'd once, so a bare top-level function in a body/controller works. **On a site whose core predates the fix it still fatals**, so code that must run on older cores should keep the guard `if(!function_exists('name')){ function name(){...} }`. A view rendered more than once per request (`renderEach`) still redeclares on the second pass, so guard functions declared inside a repeating view. Not affected either way: a page's `functions` field and `loadDBFunctions` pages, which use a single-pass `include_once`.
- **`postURL()` returns binary bodies byte-for-byte since 2026-11-26 (bug #95, fixed).** It used to `trim()` every body, which stripped the leading `00 00` off every `.ico` and corrupted any binary file that started or ended with a NUL or whitespace byte. Now the header/body split uses curl's `header_size`, and the body is trimmed only when `commonHttpBodyIsBinary($body,$content_type)` says it's text. Text callers still get a trimmed body. With `-follow` across 2+ redirects, `header`/`body` are now the final response; before, the body started with leftover headers. Older cores still corrupt binary downloads, so standalone tools that must run on them (e.g. `faviconFetch()` in `php/admin/favicon_functions.php`) call curl directly.
- **`getDBRecords`/`getDBRecord` cache by `sha1(dbname+query)` for the life of the request.** Any query whose result changes when re-run with *identical SQL* must pass `'-nocache'=>1` — most importantly `select LAST_INSERT_ID()` and `select max(x)+1` inside a loop, which otherwise hand back the first call's value and quietly assign every row the same id/sequence number.
- **A failed DB write returns the database's message WITH THE SQL STATEMENT APPENDED — never concatenate it into a user-facing message.** `addDBRecord`/`editDBRecord` fail as `Out of range value for column 'story_points' at row 1: update my_table set story_points='546464…', _euser=2 where _id=48`. The habit of writing `'Unable to save: '.$ok` therefore hands whoever mistyped a value your table names, column names, WHERE clause and column types — and on a JSON API it ships them to any token holder. Return a fixed sentence and send the detail to **`debugValue($arr)`**, which is the right sink because `php/wasql.php` renders it **only when `isDBStage()` is true, on `localhost`, or with `?debug=1`** — so a developer still sees the cause and a production user never does. (The framework's own `wasqlDebug` block, which also carries the statement, is gated by exactly that check — which is why a DB error you can see on stage vanishes in production.)
- **A single boolean `inputtype=>'checkbox'` field needs `tvals`/`dvals` explicitly, and an empty-string `dvals` is NOT the same as a blank label.** `getDBFieldSelections()` (`database.php`) only builds the checkbox's option list when `tvals` is set at all — omit it and the function falls through to `return '';` (a bare string, not an array). *(Checked 2026-08-12: every current call site — `database.php`, `common.php` — already guards this with `is_array($selections['tvals'])`/`isset()`, so an unset `tvals` renders an empty option list rather than crashing; the "Uncaught TypeError" this bullet used to describe no longer reproduces on the current core. Leaving this bullet for the still-real part below.)* Once `tvals` is supplied, a **missing or empty-string `dvals`** doesn't render blank either — `!strlen($info['dvals'])` treats `''` as "not provided" and silently copies `dvals=$tvals`, so a plain `'tvals'=>'1','dvals'=>''` checkbox displays a literal **"1"** next to it (this is why `active_options` renders `[x] 1` by default whenever a table's boolean column has no `-fielddata` override). The fix for a bare checkbox with no visible value text is `'dvals'=>'&nbsp;'` (a real, non-empty string) — already the working incantation in the CRUD-tab recipe above (`active_options=>array('inputtype'=>'checkbox','tvals'=>1,'dvals'=>'&nbsp;')`), just without this explanation of why it has to be `&nbsp;` and not `''`. Verified adding `_users.show_homepage` to byuwards.
- **FIXED 2026-08-12 in core (`wacss.js`):** a `class="wacssedit"` textarea with no `id` attribute used to never sync its typed content back. `wacss.initWacssEdit()`'s auto-id fallback checked `if(undefined == list[i].id){list[i].id='wacssedit_'+…}` — but a DOM element's `.id` property is `''` (empty string) when the attribute is absent, never `undefined`, so the condition never fired and the textarea kept `id=""`. The editor div it built was then named `'_wacsseditor'` and tagged `data-editor=""`, so its `input` listener's `document.getElementById(this.dataset.editor)` looked up `document.getElementById('')` → `null`, and the "sync the contenteditable HTML back into the real textarea" step silently no-op'd — the field posted as an **empty string** every time, with nothing erroring and the toolbar appearing to work. The check is now `if(!list[i].id){…}`, so a hand-built `class="wacssedit"` textarea (not going through `addEditDBForm`, which always assigns an id) no longer needs an explicit `id` to work around it — though giving one is still harmless. Originally found building byuwards' Email Blast composer.
- **FIXED 2026-08-15 in core (`php/admin.php`):** a `case 'backup':` inserted into the middle of `admin.php`'s big shared-fallthrough `switch(strtolower($_REQUEST['_menu']))` list (both the AJAX and full-page copies of it) meant EVERY menu listed above it — `website_grader` among ~26 others — silently ran a full synchronous `mysqldump` backup and rendered the Backup/Restore page instead of the one actually requested. PHP `case` labels with no code between them fall through with no implicit `break`, so `case 'backup':`'s side effect (`$_REQUEST['func']="backup"; $_REQUEST['_menu']="backups";`) executed for every case stacked above it too. Symptom looked exactly like "the page hangs" (mysqldump of a real-sized DB takes real, blocking time inside the request) with no clue in the requested page's own code — the tell was that the *rendered* page was Backup/Restore, not the one in the URL. Verified by driving a CDP-attached Chrome tab and reading `document.body.innerText`/screenshot, not by reasoning about the PHP alone. Fix: give `case 'backup':`/`case 'backups':` their own `break`-terminated block, separate from the generic shared-render list, in both switch copies (`admin.php` has this pattern twice — once for `isAjax()`, once for the full page).
- **A long-running request can make an UNRELATED tab in the same browser session appear to hang, if `config.xml` has `database_sessions="0"`.** That leaves PHP on its default file-based session store, which holds an exclusive lock on the session file for a script's entire runtime (`session_start()` to script end). Any other request sharing that session cookie — including just loading a totally different page — blocks on the lock until the slow request finishes. Any endpoint that can legitimately run long (an external crawl, a big report, a bulk import) should `session_write_close()` before the slow part and `session_start()` again right before it needs to write `$_SESSION` — see `website_grader_controller.php`'s `case 'run':` for the pattern. Diagnose by checking `config.xml`'s `database_sessions` value and Apache's error log for worker threads that "failed to exit" during a restart (a sign something really was stuck server-side, not just slow to render).
- **FIXED 2026-08-12 in core (`php/user.php`):** `userLoginForm()`'s placeholder text used to be silently clobbered unless you passed `-username_title`/`-password_title`. A "backward compatibility" shim (right after the defaults-fill loop) unconditionally ran `if(isset($params['-username_title'])){$params['-username_text']=$params['-username_title'];}` — and `-username_title`/`-password_title` themselves defaulted to the literal strings `'loginform_username'`/`'loginform_password'` (the field **id**, not display text) in the `$defaults` array, contradicting that same function's own docblock (`No Default`). Since the defaults-fill loop set them before the shim ran, `isset()` was true either way, so the fields' placeholder always ended up showing `loginform_username`/`loginform_password` instead of the `-username_text`/`-password_text` actually configured (or the "Username"/"password" builtin default) — verified building the Idea Garden's topnav/login forms. The stray `'-username_title'=>'loginform_username'`/`'-password_title'=>'loginform_password'` defaults have been removed from `$defaults`, matching the documented "No Default" contract — the shim itself is untouched and still works correctly for callers who *do* pass `-username_title`/`-password_title` explicitly. Also still worth knowing: consider blanking `-password_post_class` (defaults to `icon-eye`, an unstyled show/hide toggle that renders as an empty bordered box on sites without that icon font loaded).

- **`getCachedValue()` caches whatever the producer returns on a miss — including the "don't run the scan" placeholder** — and with `$hrs = 0` (no expiry) that placeholder then lives forever. The common shape for an expensive on-demand scan is a producer that checks a `$GLOBALS['RUNSCAN']` flag and returns an empty array when the caller only wanted a cached read; the first ordinary page view is a cache MISS, so the producer runs, returns `array()`, and that empty array is written to APCu/the `gsv` file (6 bytes, `a:0:{}`) and served to every later read. It is recoverable — a `$force = true` call overwrites it — but it means **an empty cached value is indistinguishable from "never scanned"**, so never render it as a silently blank column: detect the empty result and say *not scanned* (plus a button that forces the scan) instead. Also note the cache key is `sha256(namespace . '|' . producerString)`, so a producer that takes an argument (`'return pageFooScan("lrp");'`) is a **separate cache entry per argument** — forcing one scope leaves all the others empty. Inspect entries directly at `sys_get_temp_dir() . '/gsv/<sha256>.gsv'` (plain `serialize()` output) when APCu is off.

## Showing user data from JS: `wacss.setSafeHtml` / `wacss.encodeHtml` (2026-12-25)
- **`encodeHtml()` in an attribute is not enough when JS shows that attribute as HTML**: the browser decodes it first. Titles (`data-title`, `createCenterpop`, `modalPopup`, `modalTitle`) and tooltips (`data-tooltip`, `data-tip`, `data-hover`) are now cleaned: simple formatting, icons and images stay; scripts, `on*`, `data-*` and form fields are removed. The **body** passed to `modalPopup` is not cleaned.
- **Never let user data start a tooltip**: a value beginning with `js:` is run as code. Put your own text first, or use `id:`.
- In your own JS use `wacss.encodeHtml(str)` for text and `wacss.setSafeHtml(el,htm)` for HTML you do not control (3rd arg `'editor'` keeps rich text, iframes and `data-*`, and removes only code).
- **`wacssedit` textareas are cleaned when they load.** If someone then edits and saves, removed scripts/handlers are gone from the record (a console warning says so). For content that needs them and is written only by trusted people, add `data-sanitize="0"` to the textarea.
- This protects the browser that is editing. Pages that display saved user HTML still need to clean it on the server.

## Bulma / wacss layout traps (verified)
- **A `.column` width class does nothing unless the row is flex at that breakpoint.** Bulma's `.columns` is `display:block` **below tablet** — it only becomes flex from 769px up, or at every width if you add **`is-mobile`**. So `<div class="columns is-multiline"><div class="column is-6-mobile">` puts every tile on **its own line** on a phone (each one 50% wide, stacked) rather than two per row. The working combination for a wrapping tile grid is all three: **`columns is-multiline is-mobile`** on the row + a per-breakpoint width on each column (`is-6-mobile is-3-tablet` → 2 per row on a phone, 4 from tablet up).
  - The converse also bites: `columns is-multiline is-mobile` with **bare** `.column` children (no width class) gives equal-flex columns that **do not wrap** — with 7-8 tiles the last one is clipped at the box edge on a desktop. Bare `.column` is fine up to ~5 items; past that, size them.
- **Check how the site styles a bare HTML tag before using one inside a sentence.** Site bundles here set several inline-by-default tags to `display:block`, which silently breaks a paragraph into pieces: `<code>` inside a sentence renders as its own full-width band (add `display:inline` in the page `css`), and a `<a>` inside a table cell pushes an adjacent inline icon onto its own line (a `.mybox table td a{display:inline;}` rule in the page `css` is the fix). Same lesson as the `.title`/`.subtitle` `!important` trap in `CLAUDE.md`: when markup misbehaves, look at the bundle before adding your own layout.
- **`<progress class="progress is-small">` is the cheap in-table bar** — real Bulma, colour it with the same `is-danger`/`is-warning`/`is-success` modifier the rest of your states use, and give it a `min-width` or it collapses in a narrow column. Drop the whole cell on phones with `is-hidden-mobile` rather than letting a 6-column table squeeze.
- **A `<select>` on a Bulma site takes `class="select"`, NOT `class="input"`.** `input` is only for text `<input>`/`<textarea>`; on a `<select>` it renders an unstyled/mis-sized control. Bulma's canonical form is a wrapping `<div class="select"><select>…</select></div>`; a bare `class="select"` on the element is the shorthand this project accepts. For framework-built selects pass `'class'=>'select'` in the `*_options` (`buildFormSelect`, `addEditDBForm`). (Non-Bulma sites: `wacss_select`.)
- **A page's own `max-width` rule on a `.container` div can silently lose to Bulma's own `.container{max-width:960px}` desktop media-query rule** — both are single-class selectors (equal specificity), so it comes down to bundle load order, and Bulma's often wins even when the page's own `css` field looks like it should apply last. Symptom: content that should be a narrow centered column (e.g. a `max-width:640px` reading/detail layout) instead stretches wide on desktop, and anything meant to stack vertically below a fixed-width image wraps beside it instead. Fix by raising specificity rather than fighting load order: scope the rule under a parent class already on the page, e.g. `.book-section .book-container{max-width:640px;}` instead of bare `.book-container{...}` (verified 2026-09-28, apptly `/book/{slug}/{class-slug}` class detail page).

## Chart.js (the `chartjs` extra)
The bundled chart library is **`/wfiles/js/extras/chart.min.js` — Chart.js v2.8.0** (use v2 option syntax: `options.legend`, `options.title`, `scales.yAxes:[{ticks:{beginAtZero,max}}]`, `cutoutPercentage`, `maintainAspectRatio`; NOT v3+). There is **no PHP charting engine** — rendering is client-side.

### The WaSQL way: the `chartjs` tag (start here)
Write a **`chartjs` tag** in the page body (or return one from a `functions` helper) and the framework does the rest. `commonProcessChartjsTags()` (`php/common.php`) runs in the render pipeline **after `evalPHP`**, so helper-returned tags are processed normally, and it runs for `/t/1/` AJAX partials too. It rewrites the tag into `<div data-behavior="chartjs" id="…">` + a hidden `#{id}_data` block, then `wacss` builds the Chart.js instance client-side and registers it as `wacss.chartjs[divId]`.

```html
<!-- SQL form: the framework runs the query. data-db picks the connection (default = site DB) -->
<chartjs data-type="bar" data-db="pg_warehouse" data-onclick="myChartClick"
    data-popurl="/t/1/status/day/{key}" class="my-chart-box">
    SELECT to_char(d,'YYYY-MM-DD') AS label, count(*) AS value, uname AS dataset FROM … GROUP BY 1,3
    <options>{"responsive":true,"maintainAspectRatio":false}</options>
</chartjs>
```
- **Query must return `label` and `value`**; an optional `dataset` column splits it into series, optional `color`/`bcolor` columns become the palette. Otherwise you get `<error>Query Must return label, and value</error>`.
- **`[key]` substitution:** any `[foo]` in the SQL is replaced with `$_REQUEST['foo']` before it runs.
- **`data-process="funcName"`** post-processes the recordset in PHP before it becomes chart data.
- **JSON form** (data already computed in PHP — `/proc` metrics, counters): give each `<dataset>` a JSON array and supply `<labels>` yourself, plus optional `<colors>`/`<bcolors>`/`<options>`:
  ```html
  <chartjs data-type="doughnut" class="my-chart-box">
      <dataset data-label="Memory" data-borderwidth="2">[3.7,121.6]</dataset>
      <labels>["Used","Available"]</labels>
      <colors>["#48c774","#eceffa"]</colors>
      <bcolors>["#ffffff","#ffffff"]</bcolors>
      <options>{…}</options>
  </chartjs>
  ```
- Every attribute on the tag lands on the generated div, which is also the **sized box** — put your height class there and set `maintainAspectRatio:false`.
- **⚠️ SQL left in the tag runs AFTER every PHP island on the page — so PHP can never see its result.** `commonProcessChartjsTags()` is a regex pass over the **already-rendered** HTML, which means a tag's query does not run until `evalPHP` has finished the whole body. Anything you want PHP to *say about* that query — how long it took, how many rows came back, "hide this box if the result is empty" — is impossible from a tag, because the island that would print it has already run. Symptom: a timing/count printed next to a chart always reads zero. **Fix: run the query yourself in `functions` and hand the tag the JSON form above.** It's the same query and the same chart, just executed before the title instead of after it — and it puts the data fetch in the model layer where it belongs. Two details to match so the chart looks unchanged: labels and series are ordered **first-seen** (order your `ORDER BY` accordingly), and the processor only assigns `data-backgroundcolor`/`data-bordercolor` per dataset when there is **more than one** series — a single series is deliberately left uncoloured so the client-side builder can colour each slice/bar from the palette. Its palette starts `rgba(255,159,64,0.4)` (orange), `rgba(75,192,192,0.4)` (teal), with `rgb(...)` at full opacity for the borders.
- A tag's SQL also runs **once per render, unconditionally** — a chart whose numbers the page already fetched for something else is a duplicate round trip, and an expensive function (`SELECT … FROM some_fn()`) is easy to call twice this way without noticing. Deriving the chart from data already in scope costs nothing.

### Click-through: `data-onclick`
`data-onclick="myFunc"` makes bars/slices clickable; wacss calls `window.myFunc(params)` with `params.xvalue` (the clicked **label**), `params.yvalue`, `params.dataset`, `params.parent_id` (the chart div's id — `params.parent`, the element, from the other builder), plus `color`/`x`/`y`. There is no per-point payload, so **carry the drill-down config in your own `data-*` attributes on the tag** and read them back off `parent_id`, and make the **label the key you need** (e.g. `YYYY-MM-DD`, or the raw role name — not a prettified version):
```js
function myChartClick(params){
    var div=document.getElementById(params.parent_id)||params.parent;
    var url=div.getAttribute('data-popurl').replace('{key}',encodeURIComponent(params.xvalue));
    return dstPop(url,'',div.getAttribute('data-popdiv'));  // see wacss.nav(el,{nav,div,title})
}
```
Hit-testing uses **`'point'` (intersect) mode** — the click must land on the bar itself, not just its column.

**Opening a centerpop from JS** (no anchor in the markup): `wacss.nav(el,{nav:url,div:'centerpop',title:t})` takes everything from `opts`, so append a **bare** throwaway `<a>` and pass that (nav forwards every `data-*` on the element as a request parameter, so don't hand it the chart div). Targets `centerpop`, `centerpop1`, `centerpop2`, `centerpop3` **stack**, so a popup's chart can drill into `centerpop1` and leave the first popup open behind it.

### Refreshing a whole board of charts (AJAX section-refresh, no blank flash)
Reload just the chart section into its div and let the injected partial rebuild the charts from its own `data-onload`. Two things make it clean:
- **Give every chart an explicit `data-id`.** Without it the processor generates a random id per render, so each refresh registers a *new* `wacss.chartjs[…]` entry and the old ones are never reclaimed. Stable ids also sidestep the identical-tag id collision entirely.
- **Destroy orphans in the `data-onload`, not before the request** — that's what keeps the previous render on screen while the new numbers are in flight (the anti-pattern is blanking the cards and flashing a skeleton). After the swap, the old canvases are detached but still referenced, so sweep by DOM-connectedness:
```js
for(var id in wacss.chartjs){                       // in the injected partial's data-onload
    var c=wacss.chartjs[id];
    if(!c || (c.canvas && document.body.contains(c.canvas))){continue;}
    try{c.destroy();}catch(e){}
    delete wacss.chartjs[id];
}
wacss.initChartJs();                                // idempotent per div; builds only the new ones
```
Fire the refresh with `wacss.ajaxGet('/t/1/page/section','divid',{setprocessing:0})` (`setprocessing:0` stops the spinner replacing the div's contents) and dim the div with a class while it's in flight.

### How the two builders interact (not a bug — worth knowing)
`wacss.initChartJs()` first calls `initChartJsBehavior()` (which builds every `[data-behavior="chartjs"]` element and marks it `data-initialized`), then runs its own richer builder over `div.chartjs, div[data-behavior="chartjs"]`. That second pass is **not** a duplicate build: when `wacss.chartjs[id]` already exists and the div has a canvas it takes an **update path** — it rewrites the existing chart's config from the `_data` block and calls `.update()`. So charts stay at one canvas, re-calling `initChartJs()` is how you refresh a chart in place (`wacss.initChartJs('mychartid')` targets one), and `initChartJs` owns the extra types/features (`gauge`, `data-recs`, per-point colours). Putting both `class="chartjs"` and `data-behavior="chartjs"` on one container is harmless — `querySelectorAll` returns each element once.

### Gotchas (all verified the hard way)
- **FIXED 2026-08-17 in core — a `null` in a dataset's data array used to kill the whole chart.** Both builders loop the points doing `dataset.data[ds].pointbackgroundcolor` (`wacss.js` ~4573 / ~4737). On a number that's a harmless `undefined`; on `null` it threw `TypeError: Cannot read properties of null (reading 'pointBackgroundColor')`, the build aborted and you got an **empty sized box with a canvas in it** — no visible error. Both loops now skip any point that isn't an object, so padding a series with `null` to line it up with the labels (the obvious way to stop a burndown's "actual" line at today) is safe. On an older core, send a **shorter data array** than the labels array instead — Chart.js plots what it's given and stops.
- **Per-point colour keys are case-insensitive as of 2026-08-17.** The two loops disagreed: the update path read `pointBackgroundColor`/`backgroundColor` (camel), the build path read `pointbackgroundcolor`/`backgroundcolor` (lower), so per-point colours in your JSON applied on the first build and vanished on refresh, or vice versa, depending on how you cased the key. Both now accept either.
- **FIXED 2026-08-12 in core (`wacss.js` ~4550):** on the update path, `data-bordercolor` used to be ignored — every LINE chart came out default grey. When `wacss.chartjs[id]` already exists (i.e. `initChartJsBehavior` built it first, which is the normal sequence), `initChartJs` takes an update path that rebuilt each dataset as `{backgroundColor, type, data, fill, pointBackgroundColor:[], pointBorderColor:[]}` — **no `borderColor`**. Bar/doughnut were unaffected (they're coloured by `backgroundColor`), but lines lost their colour entirely on every refresh. The update-path dataset now also reads `borderColor: udatasets[ud].getAttribute('data-bordercolor') || udatasets[ud].getAttribute('data-borderColor')`, matching the other builder. (A separate typo in the same area — `dataset.pointBorderBolor[ds]=…` silently no-op'ing per-point border-color overrides — was fixed to `pointBorderColor` at the same time.)
- **FIXED 2026-08-17 in core — the literal tag name inside an HTML comment used to break the page.** The processors are regexes over the rendered HTML, so `<!-- the <chartjs> tag builds the dashboard -->` was read as a real opening tag and swallowed everything up to the next real closing tag — your markup *and* the real chart — into a hidden `_data` div. `commonProcessChartjsTags` and `commonProcessDBListRecordsTags` now mask HTML comments (`commonMaskHtmlComments`/`commonUnmaskHtmlComments`) before matching, and their tag regexes were tightened so `<chartjsfoo>` can't match `<chartjs`. Note the trigger was always the **literal `<chartjs`** — prose mentioning "the chartjs tag" with no angle bracket was never affected. On an older core, or in any tag processor added since, use a PHP comment (`<?php /* … */ ?>`) instead.
- **An `<options>` block replaces wacss's default options wholesale.** `initChartJsBehavior`'s defaults set `events:false` and `tooltips.enabled:false`; `initChartJs`'s second pass then replaces the whole object with either your `<options>` or `{responsive:true}` — which is why `line`/`bar`/`horizontalbar`/`doughnut` charts have working tooltips even with no options at all. **`pie` is the exception**: it is built once by the first pass and its update branch never re-options it, so it kept `events:false` for its whole life. **Fixed 2026-08-17** — pie is now interactive by default, and the rule lives in `wacss.chartjsWantsTooltips(el)`: **`data-tooltips="1"`** turns hover tooltips on for any chart type, **`data-tooltips="0"`** gives back a display-only pie. It is applied to the *defaults* only, so an `<options>` block you supply is still used verbatim — if you supply options and want hover, set `tooltips` yourself. `data-stacked` and `data-beginatzero` mutate `options` *after* yours is parsed but are safe as of **2026-08-17** — both now route through `wacss.chartjsAxes(options)`, which creates `scales.xAxes[0]`/`yAxes[0]`/`.ticks` only if missing and leaves everything you supplied intact. Before that date `data-beginatzero` could never work at all (four inverted `undefined ==` guards plus an out-of-scope `lconfig` reference) and `data-stacked` threw a `TypeError` on any chart with no `<options>`. Still avoid `data-title` / `data-legenddisplay` / `data-render` alongside your own options — those remain unguarded (`data-render` assumes `options.plugins.labels` exists).
- **A chart in a fixed-height box fills it as of 2026-08-17 — on older cores, set `maintainAspectRatio:false` yourself.** Nothing in core used to set `maintainAspectRatio`, so Chart.js applied its own default of `true` and held a 2:1 ratio regardless of your `style="height:260px"`. Both builders now set it to `false` when the chart div carries an **explicit inline height** and your `<options>` didn't already specify it. Note the gate: a chart sized by a CSS class or by its parent is deliberately untouched, because `maintainAspectRatio:false` on an auto-height container collapses the canvas — so if you size charts by class, keep setting the option yourself. Make the option set **complete** (`responsive`, `maintainAspectRatio`, `legend`, `tooltips`, `scales`, …), not a patch. Everything is a plain PHP array up to the `json_encode`, so per-chart tweaks are just array writes on the shared builder's return value (`$o['scales']['xAxes'][0]['display']=false;`).
- **Data labels come from `chartjs-plugin-datalabels`, and it draws by default.** The plugin registers itself globally with `display:true`, so labels appear on every chart whether or not you configure them; turn them off per chart with `plugins:{datalabels:{display:false}}` in your `<options>`. Note that core's own default option set configures **`plugins.labels`** (`wacss.js` ~4054) — that is the key for a *different* plugin, `chartjs-plugin-labels`, which is **not shipped in this repo**. That block is dead config; don't copy it into your options expecting it to do anything.
- **⚠ A dataset-level `data-backgroundcolor` SILENTLY SUPPRESSES the `<colors>` array on a doughnut/pie.** wacss reads the dataset attribute first and only falls back to `<colors>` when it is absent (`wacss.js` ~4877: `udatasets[ud].getAttribute('data-backgroundColor') || ((type=='doughnut'||type=='pie') ? colors : colors[ud])`). Emit both — a habit that's harmless on bar/line, where one colour per dataset is correct — and every slice **and every legend swatch** comes out the same colour: a solid ring with a legend that looks broken. Note this is NOT the 2026-07-28 core solid-ring bug (that one was core assigning a single colour itself); this is the caller handing wacss a single colour and winning. Fix: for `doughnut`/`pie` emit only `<colors>`, never `data-backgroundcolor` on the dataset.
- **One colour per *dataset*, in every form — you cannot colour bars individually.** `<dataset data-backgroundcolor="#hex">` is read with `getAttribute`, so it is a string; the update path's per-point `data[ds].backgroundColor` branch mutates that string and silently does nothing. Only `doughnut`/`pie` take the whole `<colors>` array (one colour per slice). For a bar chart where each bar wants its own colour, either switch form or hand-roll the canvas.
- **Colours in the single-query SQL form:** with more than one `dataset` value, core assigns each series a colour from a fixed **15-entry** rgba palette, so you can't get semantic colours (green success / red error) that way — use per-`<dataset>` `data-backgroundcolor` (JSON form, or SQL inside each `<dataset>`). The palette **wraps** as of 2026-08-17 (`$colors[$i % count($colors)]`, `php/common.php` ~8358); before that a query returning 16+ distinct `dataset` values emitted PHP 8 `Undefined array key` warnings and left the 16th series onward uncoloured, which is why older pages cap categorical queries at `LIMIT 15`.
- **AJAX-refreshed sections:** only `wacss.initOnloads()` runs after an AJAX injection, not `wacss.init()` — so re-run the chart init from the injected partial's `data-onload` (`data-onload="wacss.initChartJs();"`). Builds are idempotent per div, so this is safe on every refresh.
- **Two identical chart tags used to collapse onto one DOM id.** The processor looped over each matched tag and replaced it with `str_replace($chartjs_tag,…)`, which rewrites *every* identical occurrence — so two tags whose markup matched character-for-character (easy: two cards showing the same numbers) produced two divs sharing one generated id, and the later loop pass found nothing left to replace. Fixed 2026-07-28 with `commonReplaceFirst()`. Symptom to recognise on an older core: `document.querySelectorAll('#'+id)` returns two elements, and anything that builds **by id** (e.g. `wacss.initChartJsBehavior(divId)`) draws a second canvas into the first div's box, overflowing onto whatever follows. Build with the **no-argument** call instead — it walks elements and honours `data-initialized`, so it is immune.
- **Deploying to a site with an older core** — four bugs were fixed 2026-07-28; a site whose `php/common.php` / `wacss.js` predate that will still show them, and `wacss.min.js` must be re-minified for the JS fixes to take effect:
  - doughnut/pie built by `initChartJs` (either path) got **one** `backgroundColor` instead of the per-slice array → **solid rings**. Bar/line were unaffected.
  - the multi-dataset SQL form died on **PHP 8**: `json_encode(array_values($labels,JSON_…))` passed the flags as a second argument to `array_values()` → `ArgumentCountError` (`php/common.php` 8410/8413/8419).
  - `chart.min.js` lazy-load race: `wacss.loadScript` is async and both initializers bailed on the same call with no retry, so charts could silently never draw. Now they re-try every 250ms up to `wacss.chartjsWaitsMax`. Belt-and-braces on an old core: load it with a plain synchronous `<script src="/wfiles/js/extras/chart.min.js">` in the page body (framework asset — fine to include; the page's own css/js fields are the auto-injected ones).
  - identical tags sharing a generated id (see the bullet above).
  - The `dblistrecords` tag processor had the same whole-string `str_replace` and so had the same shared-id/skipped-tag behaviour with byte-identical tags — **fixed 2026-08-12** by switching it to `commonReplaceFirst()` too (`php/common.php` ~8639), same as `chartjs`. Any *other* tag processor found with the same whole-string `str_replace` pattern still needs the same one-line fix applied when someone hits it.
  - Page-level workaround if you can't update core: from a `data-onload`, deferred a tick so it runs after `wacss.init()`, destroy `wacss.chartjs[div.id]`, remove the div's canvases, `removeAttribute('data-initialized')`, then `wacss.initChartJsBehavior(div.id)` — that builder honours `<colors>`. Flag each div as done so refreshes only build new ones.
- **Fully hand-rolled alternative** (what to do if you want nothing to do with the above): give canvases a non-triggering class, stash the v2 config in a `data-chart` attribute via `htmlspecialchars(json_encode($cfg),ENT_QUOTES)`, and in your own JS destroy prior instances then `new Chart(cv.getContext('2d'),cfg)`. Race-free and idempotent, but you give up `data-onclick`, `data-db` and the SQL forms.

## Machine-facing pages (REST / JSON-RPC / MCP endpoints)

A WaSQL page makes a perfectly good API endpoint — routing, auth and DB access are already there — but four framework behaviours will bite you, and each one produces a response that *looks* fine to a browser and is unusable to a client. All verified building page-based `/api` and `/mcp` endpoints (2026-08-06).

- **Auth is already solved — do not build tokens.** `php/user.php`'s bootstrap accepts **`WaSQL_auth: {token}`**, **`Authorization: Bearer {token}`** and `_auth=`, decodes via `userDecodeAuthCode()` and populates `$USER` *before your controller runs*. So `isUser()`, `$USER` and every permission helper behave exactly as they do in a browser session, and the request genuinely **is** that user — no second authorization model to get wrong. (This is how `wamcp` and `dasql` authenticate.) The trade-off to state plainly: a WaSQL token is full user access — no scopes, no expiry, and revoking means disabling the account.
- **The controller MUST `exit` after emitting output.** Otherwise the view and template render after it and wrap your JSON in page chrome; every client then fails to parse a 200. Same rule for non-JSON output: a page action that streams an image must `exit` immediately after the bytes.
- **The page's `body` must be EMPTY, not a stub.** A body containing anything (even `stub body`) is emitted *before* the controller's output, so the response begins with that text and is no longer valid JSON. This collides with the PostEdit empty-field rule (`postedit.md`) — stub the body to get the file mirrored, then set it back to `''` in the DB once the page works.
- **WaSQL answers HTTP 200 by default.** Nothing sets a status for you, so `http_response_code(4xx)` has to be called explicitly or every error is a 200 carrying an error-shaped body — which most HTTP clients treat as success.
- **Reaching shared code:** `loadDBFunctions($name,$field)` (see *Cross-page includes*) is what lets several endpoint pages share one core — e.g. an `mcp` page loading the `api` page's `functions`. A shared library does not need a page of its own, which matters because PostEdit will not mirror a page created mid-session.
- **If you are speaking MCP**, copy the response shapes from `php/admin/wamcp_functions.php` rather than the spec: `initialize` → `protocolVersion`/`capabilities`/`serverInfo`/`instructions`; `notifications/initialized` → literally `{}`; a tool result is `array('content'=>array(array('type'=>'text','text'=>…)),'isError'=>bool)`. Answer auth failures with **HTTP 200 + a JSON-RPC error**, never 401 — a 401 makes MCP clients start an OAuth discovery flow and buries the real cause.

## Server / system health in PHP
The web PHP runs **as apache on the site's own Linux host**, so for a health/monitoring page you can read metrics locally without SSH:
- **Direct `/proc` reads** (most reliable): `file_get_contents('/proc/meminfo')` (MemTotal/MemAvailable, KB), `/proc/loadavg` (1/5/15m + running procs), `/proc/uptime` (secs since boot), `/proc/cpuinfo` (`model name`, count `^processor` lines). Plus native `disk_free_space($path)` / `disk_total_space($path)`.
- **Framework helper:** `loadExtras('system'); $info=getServerInfoLinux();` returns `load_averages`, `uptime`/`uptime_verbose`, `cpu_info`, `memory_usage` (with shell fallbacks). `php/extras/system.php`.
- **Shell when needed:** `cmdResults($cmd)` → `['stdout','stderr','rtncode','runtime']` (via `proc_open`).
- **Windows hosts: never shell out to `wmic`.** `wmic.exe` is gone from Windows 11 24H2+ / Server 2025; `cmdResults` then returns empty stdout and anything parsing it silently yields zeros (bug #93: `systemGetMemory()` threw `DivisionByZeroError`). Use `loadExtras('system'); $rows=systemWinCim('Win32_OperatingSystem',array('TotalVisibleMemorySize','FreePhysicalMemory'));` — it runs `Get-CimInstance` via `powershell -EncodedCommand` and returns rows with **lowercase keys** (array values joined with `;`, booleans stay booleans). Pass dates as a PowerShell calculated property (`"@{n='bootdate';e={\$_.LastBootUpTime.ToString('yyyy-MM-dd HH:mm:ss')}}"`) — raw CIM dates JSON-encode as `/Date(ms)/`. On failure it returns `[]` and `systemWinCimError()` has the reason, so always guard divisions on the result.
- **Network stats helpers (`php/extras/system.php`, Windows + Linux):** `systemNetStats()` → one row per adapter (status up/down, link `speed` in bits/s, `ipv4`/`ipv6`(global only)/`gateway`/`dns` as `;` lists, `rx_/tx_` `bytes|packets|errors|drops`, and live `rx_rate`/`tx_rate` in bytes/s). ⚠️ The rate is a **delta of two counter samples ~1s apart, so the call takes ~1s on Linux and ~4s on Windows** (PowerShell loads the NetAdapter/NetTCPIP modules). Counters are since boot/adapter reset; there is **no history** — a trend line would need your own sampler writing to a table. `systemNetConnections()` → TCP/UDP sockets with `process`/`pid`, `local`/`remote`, `state` normalised to Windows names (`Established|Listen|TimeWait|CloseWait|UDP`); on Linux (`ss -tunap`) the process column is blank for sockets the web user doesn't own. Admin presentation helpers in `php/admin/system_functions.php`: `systemChartBoxes()` (reusable doughnut/bar boxes), `systemNetworkTiles/Charts/Rows`, `systemConnectionTiles/Charts/Rows`, `systemFormatSpeed()`. Note `systemGetNetworkAdapters()` returns early via `net_get_interfaces()` — its `wmic`/`ip -j` branches are dead code on any PHP >= 7.3.
- **System admin tabs (redesigned 2026-11-19): tiles + charts first, table last.** Every tab sets `$tiles` (via `systemStatTiles`) and `$charts` (via `systemChartBoxes`) before `setView('list',1)`; the `list` view skips the table when `$recs` is empty (Memory, Uptime/Load). `systemChartBoxes()` takes boxes `{id,title,labels,data,colors,[type doughnut|bar],[datasets:[{label,data,color}]],[max],[height],[grow]}` - `datasets` gives multi-series bars (per-dataset `data-backgroundcolor`), `max` caps the y axis (use 100 for percentages). New `php/extras/system.php` helpers: `systemCpuInfo()`, `systemCpuLoad()` (per-core % right now; Linux samples `/proc/stat` 0.5s apart), `systemUptimeInfo()`, `systemWinProcessPerf()` (per-process CPU now, normalised so the column sums to real utilisation), `systemWinExtraInfo()` (GPUs, BIOS, page file, commit). ⚠️ **Windows `pcpu` is now current CPU, not a share of cumulative CPU time** - `tasklist` only knows the latter, which made System Idle Process read 98% and the total ~100%. Long tile values (>16 chars) auto-shrink to 16px and wrap instead of ellipsising.
- **Admin tab controllers: pre-select a fallback view.** If code in a controller throws, `evalPHP` prints the error and abandons the rest of that controller — `setView()` never runs, so the *default* view (whole page + menu) renders nested inside the AJAX target and duplicates ids. `admin/system_controller.php` pre-calls `setView('list',1)` with empty `$recs` for tab requests so a failure shows the error plus an empty list.
- **Caveat:** apache often can't stat a DB's data dir (e.g. postgres `0700 /var/lib/pgsql`), so `disk_*_space` there returns false — fall back to reporting logical size (`pg_database_size`, `SUM(data_length+index_length)`).
- **DB server health:** MySQL uptime/threads via `performance_schema.global_status` (or `SHOW GLOBAL STATUS LIKE 'Uptime'` → `$rec['value']`), `@@max_connections`. PostgreSQL via a named connection: `dbGetRecord('conn', "SELECT pg_postmaster_start_time(), (SELECT count(*) FROM pg_stat_activity) …")`.

### A REMOTE host's OS metrics, when it exposes `file_fdw` probe tables
Some Postgres deployments publish `public.system_*` foreign tables (`file_fdw` over a `PROGRAM` option) so a plain `SELECT` returns that **database host's** `/proc`, `df`, `ps`, `ss`, `systemctl` and `journalctl` state — no SSH and no agent. Where present the set runs to roughly 17 tables; a *Server Health* panel on a dashboard page is the typical consumer. Four rules generalise to any such table set, and they shape the code more than the SQL does:
- **Every `SELECT` forks a command on the far host and there is no stored history.** So nothing can be a trend line without your own sampler, and any panel must be honest that a counter is a since-boot total, not a rate. Roughly half the columns are counters (`system_stat_cpu`, `system_diskstats`, `system_net_dev`, `system_vmstat`); plotting them raw draws a line climbing forever.
- **Probe cost is per-SELECT, and the round trip dominates it** (~265ms each on a LAN vs ~1-25ms of actual shell work). Batch aggressively: pull each table into a **CTE once** and emit metrics as a `UNION ALL` of `(metric, value::text)` rows, and flatten the multi-row tables onto one common `(kind,label,v1,v2,v3,txt)` shape in a second query. Four queries beat fourteen by a second of page load. Give each UNION a **fixed literal first branch** (`SELECT 'probe' AS metric, 'ok' AS value`) — it pins the column names and types no matter which branches you composed in, and its arrival is your proof the query ran.
- **The table set differs per host, so ask the catalog first** and compose from what exists (`SELECT table_name FROM information_schema.tables WHERE table_schema='public' AND table_name LIKE 'system%'` — match on `system%` and filter the underscore in PHP rather than fighting LIKE escaping in a heredoc). One missing table otherwise fails a whole batched query.
- **An empty result is ambiguous and must never render green.** The probes that shell out to optional tooling return **no rows** rather than erroring when the tool is missing or unreadable by the `postgres` OS user, so "0 failed units" and "could not look" are indistinguishable from SQL. Render those as neutral, say "returned nothing", and list them in a footnote.

---

## Field-level encryption — the `fieldcrypt` extra (added 2026-12-04)
To store sensitive values (SSNs, gov ids, passport numbers) encrypted in any database or file, use `loadExtras('fieldcrypt');` (`php/extras/fieldcrypt.php`):
```php
loadExtras('fieldcrypt');
$enc  = fieldEncrypt($govid, $dist_id, $CONFIG['dumpgov_key']);   // "v1:..." | null (empty input) | false (error)
$govid= fieldDecrypt($enc,  $dist_id, $CONFIG['dumpgov_key']);   // plaintext | null | false (wrong key/aad/tampered)
if($govid===false){ $err=fieldCryptLastError(); }
echo fieldMask($govid);                                          // 111-22-3333 -> ***-**-3333 (last 4 kept)
fieldIsEncrypted($v);                                            // looks like a v1 value?
```
- **Format v1:** `v1:` + base64(iv[12] . tag[16] . ciphertext). AES-256-GCM with a random IV per value, and the AES key is `sha256($key)`. The key must be at least 32 characters; keep it in `config.xml`, never in page code.
- **`$aad`** binds a value to its row: pass the row id (e.g. `dist_id`) on both encrypt and decrypt, so a value copied onto another row won't decrypt. GCM authenticates, so a wrong key, aad or tampered value returns `false` rather than garbage.
- **Don't decrypt in SQL.** There's deliberately no SQL function for it: anyone who can run SQL on that connection could decrypt everything. Decrypt in PHP, only for the columns and users that need it, and show `fieldMask()` by default.
- **This replaces `encrypt()`/`decrypt()` in `common.php`.** Those are a reversible byte shift keyed by the salt, not encryption, so don't use them for anything sensitive. dexpdq's `commonEncryptGovId()` still uses them, and that's slated to move to `fieldEncrypt`.
- **Interop:** any code that does `openssl_encrypt($plain,'aes-256-gcm',hash('sha256',$key,true),OPENSSL_RAW_DATA,$iv,$tag,$aad,16)` and stores `'v1:'.base64_encode($iv.$tag.$ct)` produces compatible values. The dexpdq SFTP-DUMPGOV producer (script 4265) builds `dumpgov.sqlite` this way, with `$aad` = `dist_id`, and stores a `meta.key_check` that decrypts (aad `meta`) to `dumpgov-key-check`.

## SFTP — which extra to use (verified 2026-08)
Four SFTP extras exist and they are **not interchangeable**; picking wrong wastes an afternoon on an error that looks like bad credentials but is not. Decide by what the *server* runs, not by which file looks newest:
- **`sftp3.php`** (phpseclib 3.0.56, vendored at `php/extras/phpseclib3/` with a hand-written PSR-4 `autoload.php` — no composer). **Default choice.** Pure PHP: needs no extension, no root, and — the reason it exists — its crypto is **not governed by system crypto-policies**. Functions follow the `-param` convention and return an **error STRING** on failure, never throw: `sftp3Connect`, `sftp3PutFile`, `sftp3GetFile`, `sftp3ListFiles`, `sftp3DeleteFile`, `sftp3HostKeyFingerprint`. **⚠️ Test failures with `sftp3IsError($rtn)`, not `is_string($rtn)`** — `sftp3GetFile` returns the local path (a string) on *success*, so `is_string()` reports a successful download as a failure. Error strings always start `sftp3<Function> Error: `, which is what `sftp3IsError()` matches. Pass `-remote_dir` + plain filenames (it `chdir`s first, so names read like WinSCP's). `-part` uploads to `name.part` then renames, so a polling consumer never sees a partial file. `-fingerprint` verifies the host key **before** the password is sent. Tester: `php php/extras/sftp3Test.php --host=… --user=… --hostkey-only` prints the fingerprint to pin.
- **`nativeSFTP.php`** — object API (`new NativeSFTP($cfg)` → `connect`/`chdir`/`rawlist`/`upload`/`exec`), **throws exceptions**, and since 2026-08 it **auto-selects a driver**: ext-ssh2 when loaded (that code path is untouched), else the same vendored phpseclib 3. So it now works on servers without the extension, and code written against it keeps running unchanged. Force with `'driver'=>'ssh2'|'phpseclib'`, read back via `getDriver()`. Two driver differences: `pwd()` shells out under ssh2 (fails on SFTP-only servers) but uses the SFTP protocol under phpseclib; a **relative path stays relative to the login dir under phpseclib, while ssh2 forces every path absolute from `/`**. Use this when you want the class API or `chdir`-style stateful sessions; use `sftp3.php` for one-shot pushes. To install the extension anyway, pin **`ssh2-1.4.1`** — bare `pecl install ssh2` resolves to the PHP 7-only 1.3.1 and won't build on PHP 8.
- **`sftp.php`** (the phpseclib **0.3.x** copy in `php/extras/phpseclib`, headers say "PHP versions 4 and 5"). Legacy only. Its kex/hostkey list is `diffie-hellman-group1/14-sha1` + `ssh-rsa`/`ssh-dss`, so it fails against most current servers. Don't build on it; don't confuse the directory with `phpseclib3/`.
- **php-curl `sftp://`** — tempting (RHEL's curl *is* built with sftp, so it costs nothing to install) but has **no per-request kex/hostkey control**, so it is unfixable when negotiation fails. Diagnostic script kept at `php/extras/sftpCurlTest.php`.

**⚠️ RHEL 9 + a legacy appliance = a handshake failure that is not your password.** RHEL 9's DEFAULT crypto policy sets `rh-allow-sha1-signatures = no`, which disables SHA-1 signature verification **inside OpenSSL**. Anything verifying host keys through OpenSSL — the OpenSSH CLI, libssh, and therefore php-curl — then refuses a server whose only host key is `ssh-rsa` (RSA/SHA-1), and **`-o HostKeyAlgorithms=+ssh-rsa` does not help**: OpenSSH drops an algorithm it cannot verify with, so you get the same `no matching host key type found. Their offer: ssh-rsa`. php-curl reports it as `curl_errno` **2, "Failure establishing ssh session"** — before authentication, so credentials are never tried. WinSCP connects fine from Windows, which makes the endpoint look healthy and sends you hunting the wrong thing.
- **Confirm in one line:** `ssh-keyscan -p 22 host` shows what the server offers (keyscan doesn't validate, so it prints a key `ssh` will refuse); `ssh -vv` says `kex: host key algorithm: (no match)`.
- **Fix:** use `sftp3.php` — phpseclib verifies RSA/SHA-1 with its own bignum math and plain `hash('sha1')` digests, which the policy doesn't govern. Do **not** reach for `update-crypto-policies --set DEFAULT:SHA1`: it re-enables SHA-1 signatures host-wide for every SSH and TLS consumer to accommodate one vendor's appliance. It is useful *temporarily* to prove credentials and paths by hand (`sftp -P 22 user@host`, then `update-crypto-policies --set DEFAULT` to revert).
- phpseclib wants **gmp or bcmath**; without either, key exchange runs on pure-PHP bignums and the handshake gets slow. `sftp3Test.php` reports which engine is in use.

## Database backup & restore (`dumpDB` / `sh/db_import.sh`)
Every admin backup path (`/admin/export?func=db`, the Tables page's *Backup now*, `php/admin.php`'s `backup` action) calls **`dumpDB($table='')`** in `php/database.php` — it shells `mysqldump` (overridable via the `backup_command` config), writes to **`sh/backups/{dbname}__{Y-m-d_H-i-s}.sql`**, and returns `['afile','command','result','success'|'error']`. Two platform facts matter: on **Linux** the command is piped `| gzip -9 > file` (so backups are **`.sql.gz`**), while on **Windows** `proc_open` runs with `bypass_shell`, so `>`/`|` would be passed to mysqldump as literal arguments — the dump is captured from stdout and written by PHP instead.
- **⚠️ A MySQL 8 dump will not import into MySQL 5.7 / MariaDB.** MySQL 8's default table collation is `utf8mb4_0900_ai_ci`, mysqldump stamps it into every `CREATE TABLE`, and an older server stops on the first one: `ERROR 1273 (HY000) at line 25: Unknown collation: 'utf8mb4_0900_ai_ci'`. **No mysqldump flag fixes this** — `--compatible` doesn't touch collations. It is a text rewrite (`utf8mb4_0900_*` → `utf8mb4_unicode_ci`, and `utf8mb3` → `utf8` for the 8.0-renamed charset).
- **Prefer to downgrade at the destination**, which is the side that knows what it supports: **`sh/db_import.sh {dbname} {file.sql|.sql.gz}`** queries `information_schema.collations` on the target and pipes the dump through `sed` only for the names that server lacks (it also picks the `CREATE DATABASE` charset to match, reads `.gz` directly, and passes the password via `MYSQL_PWD`).
- **Portable dumps at the source** are opt-in: set config **`backup_portable=1`** and `dumpDB` applies the same rewrite (`dumpDBPortableSQL()` in-process on Windows, `dumpDBPortableFilter()` as a pipeline `sed` on Linux). Off by default because it also changes the collation when restoring back onto MySQL 8. The local dev box runs **MySQL 9.2**, so every dump it produces needs this to reach the older stage servers.
- **⚠️ A new row in `php/schema/config.csv` does NOT appear on existing sites.** `schema.php`'s `case '_config'` loads that CSV only when it **creates** the table, so a setting added later is invisible in the admin Config page and stays unset. `configCheckSchema()` (run by the config page's default view) now upserts the missing rows with an empty `current_value`; until a site loads that page, set the value in **`config.xml`** instead. Precedence: `config.xml` first, then `_config` rows **override** it (`php/database.php:48`) — but only rows whose `current_value` is non-empty.

### Scheduled backups — `<database backup="daily|weekly|monthly">` (`php/backup.php`)
Add `backup="daily"` (or `weekly`/`monthly`) plus a **required** `backup_dir` to a `<database>` tag in `config.xml`; **`cron_scheduler.php` launches `php/backup.php databases` detached** when one is due, so no extra cron entry is needed. Optional: `backup_time="02:30"` (don't start before then), `backup_email` (failure notice, max once/24h), `backup_require_mount="1"` (fail unless `backup_dir` is a mount point). `backup_dir` is **never created** - missing/unwritable = logged FAIL (`logs/backup.log`) + retry hourly. Engines: mysql/mysqli (`mysqldump`), postgres (`pg_dump`), sqlite (`VACUUM INTO`, safe while in use). Files: `{dbname}_{YYYY-MM-DD}.sql.gz` (`.sqlite.gz`; the config `name` is used when two jobs share a dbname, and always for sqlite). Retention: daily = newest 10 + newest of each of the last 5 prior months, weekly = newest 5 + 5 months, monthly = newest 10; pruned only after a successful backup. Passwords are never on a command line or in the log (mysql temp `--defaults-extra-file`, postgres temp `PGPASSFILE`, both 0600 and deleted after). `.part` file + gzip read-back verify before the rename, so a half-written file never looks like a backup. A `flock` on `php/temp/backup.lock` stops overlapping runs; failure/notify state lives in `php/temp/backup_state.json`. CLI: `php backup.php [databases] [force [name]]`; bare `php backup.php` also runs the **legacy** site-block `backup="1"` mode (`backup_retain_days` age cleanup - never share its `backup_dir` with the new mode).

## `_triggers` — DB record lifecycle hooks
A table can have `_triggers/{table}/{table}._triggers.functions.{id}.php` defining specially-named functions the framework auto-calls around writes and reads. **Naming: `{table}{Event}`** where Event ∈ `AddBefore`/`AddSuccess`/`AddFailure`, `EditBefore`/`EditSuccess`/`EditFailure`, `DeleteBefore`/`DeleteSuccess`/`DeleteFailure`, `GetRecord`. Special `_users` hooks: `_usersLogin`/`_usersLogout`. **Each function receives an array (`$params`) and MUST return it.**
```php
function calendar_eventsAddBefore($params=array()){
    $params['content']=encodeJson(commonParseIni($params['content_ini']));
    return $params;   // MUST return
}
```

## `_prompts` — saved query/code console (NOT AI prompts)
`_prompts/{name}/{name}._prompts.body.{id}.{ext}` are the saved bodies of WaSQL's built-in query/code runner console: `sql_prompt_{dbname}` (SQL for a named DB connection), `php_prompt` / `code_prompt` (PHP/Python scratch snippets). They are NOT LLM prompts.

## `cron_*` pages
Scheduled tasks are pages named `cron_*` whose logic lives in the **`body`** field (`.php`), run headless via a `/t/1/{page}` URL. Pattern:
```php
$ok=commonCronLogInit('cron_sendmail');
$recs=getDBRecords(['-table'=>'sendmail','sent'=>0,'-limit'=>60,'-nocache'=>1]);
if(!isset($recs[0]['_id'])){ commonCronLog('nothing to do'); return; }
foreach($recs as $rec){
    $ok=sendMail(decodeJson($rec['sendopts']));
    editDBRecordById('sendmail',$rec['_id'],['sent'=>1,'sent_date'=>'NOW()']);
    commonCronLog($ok);
}
```
A `_cron` table tracks jobs (`run_cmd` URL, `run_every`, `cron_pid`, `running`); `cron_check_crons` is a watchdog that resets dead jobs.

- **A page cron is an anonymous HTTP GET** (`cron.php` → `postURL("https://{name}/{run_cmd}")`), so a `cron_*` page must NOT have the stub's `if(!isUser())` login gate. To lock it down, check the params cron.php appends to the URL: `$_REQUEST['cron_id']` + `$_REQUEST['cron_pid']` must match a `_cron` row with `running=1` (also `cron_guid`, `cron_name`). Set `run_as` on the `_cron` row instead if the job truly needs a logged-in `$USER`.
- In that web request `commonCronLog()` can't find the job (it looks up by the *web server's* pid), so it just echoes — which is fine, the response body is what lands in the cron log. Return/echo a plain-text log from the page.
- **Share logic with a sibling page** via `loadDBFunctions('otherpage','functions')` — the 2nd arg picks the field (default `body`, which is right for `functions_common`).
- **Emails rendered from `<view:>` blocks must be built during BODY render** (gotcha #4) — so have the controller just pick a `run` view and let `<view:run><?=myCronRun();?></view:run>` do the work and call `renderView('email_x',…)`.
- Example: dis `cron_awardco` (hourly; claim-before-send dedupe table, stage redirect of all mail).

---

## A reserved word as a column name makes a table unreadable (verified 2026-08-18)

A column called **`cursor`** made `getDBRecord()`/`getDBRecords()` return an **empty
array** for every row in the table, while `select * from that_table` over raw SQL read
the rows perfectly.

`CURSOR` is a MySQL reserved word, and WaSQL's read path enumerates column names into the
SELECT **without backticking them**, so the generated statement is a syntax error. The
error goes to the DB layer and the helper hands back an empty array — which is
indistinguishable from "no rows".

That is the expensive part: it presents as *"the record does not exist"*, so you go
looking at permissions, `-nocache`, and whether the insert committed, and none of that is
where the problem is.

**Rule: never use a reserved word as a column name.** The ones most likely to be reached
for in app schema: `cursor`, `order`, `group`, `key`, `range`, `rank`, `system`, `status`
is fine but `condition`, `interval`, `lead`, `lag`, `usage`, `read`, `write` are not.
When a table reads as empty through the helpers but fine over raw SQL, check the column
names before anything else.

Live example: an import-jobs table whose `cursor` column had to be renamed `page_cursor` before the helpers would read it.

## A page's `css`/`js` are page-scoped — shared styles belong in the template

The same rule as `functions`, and just as easy to forget: a page's **`css` and `js` fields
only load on that page**. Reuse another page's markup and you get the markup with none of
its styling — no error, no console warning, just an unstyled block.

It presents as "the CSS didn't load", which sends you to `?_menu=clearmin` and the `w_min`
bundle. The bundle is fine; the rules were never in it for *this* page.

**Where things belong:**

| shared by | put it in |
|---|---|
| one page | that page's `css` / `js` / `functions` |
| two or more pages | the **template's** `css` / `js`, or `functions_common` |

**Move it, don't copy it.** Two copies of a CSS rule drift; two copies of a *function* are
fatal — `Cannot redeclare` the moment one page loads both. When a shared helper moves to
`functions_common`, delete it from the page it came from in the same edit.

**Take the media queries with it.** A responsive rule left behind in the page that
originally owned the layout is a bug waiting for the next page that reuses the markup.

After editing a template's `css`/`js`, clear `css_min`/`js_min` on the template row and
hit `?_menu=clearmin`, or the old bundle keeps serving.

Live example: a new page reused an existing page's list markup and rendered unstyled
until that list/card/chip/tile layout moved out of the page `css` and into the shared
template.

## Calling a JSON REST API — use `postJSON()`; its limit is POST-only (verified 2026-08-18)

**`postJSON($url,$json,$params)` sends a raw JSON body.** It is the right first choice and
it does more than it looks like: it wraps `postBody()`, which handles content-type,
encoding, timeouts, SSL, cookies, redirects and **HTTP basic auth**:

```php
$res=postJSON($url,encodeJson($body),array(
    '-authuser'         => $user,          // basic auth, no manual base64 needed
    '-authpass'         => $token,
    '-headers'          => array('Accept: application/json'),
    '-timeout'          => 60,
    '-timeout_connect'  => 15
));
// $res['body'] is the response; $res['headers'] the parsed response headers
```

There is also `postXML()` for the same job with an XML body.

**Do NOT reach for `postURL()` for a JSON API** — that one builds its payload with
`http_build_query()` on the dashless params and has no raw-body option, so it can only
send form-encoded data. It also has a silent footgun even when you only want it as a
GET/PUT/DELETE client: **any option key without a leading `-` is treated as a query
param.** Pass `'skip_error'=>1` (no dash — it's checked dashless at the bottom of the
function) alongside a URL that already contains `?a=b` and `postURL` appends
`?skip_error=1`, producing `...?a=b?skip_error=1` — a malformed request the remote
rejects with 400/500. Every key you pass must start with `-` (`-method`, `-headers`,
`-nossl`, `-timeout`, `-timeout_connect`); to suppress the connection-error `echo`+`exit`,
just *omit* `skip_error` entirely (it only exits when explicitly set falsy).

### Other verbs: pass `-method`

`postBody()` (and so `postJSON()`/`postXML()`, which hand their `$params` straight to it) honours
**`-method`**: when set it calls `CURLOPT_CUSTOMREQUEST` with the upper-cased verb instead of `CURLOPT_POST`.
That covers a REST client's PUT / PATCH / DELETE with the same basic-auth, timeout and header handling:

```php
$res=postJSON($url,encodeJson($body),array(
    '-method'          => 'PATCH',      // ServiceNow record update; PUT for Jira, DELETE, ...
    '-authuser'        => $user,
    '-authpass'        => $token,
    '-timeout'         => 60,
    '-timeout_connect' => 15
));
```

(Older notes said `postJSON()` could only POST and recommended raw `curl_*` calls — that is no longer true.)
Two habits worth keeping either way:

- **Always set both timeouts.** A remote API with no timeout is how one slow vendor turns
  a five-minute cron slot into a hung PHP process.
- **Translate the vendor's error body into one sentence.** Every API reports errors
  differently (Jira `errorMessages[]`/`errors{}`, ServiceNow `error.message`, most others
  `message`), and surfacing a bare `HTTP 400` sends somebody to read a log they cannot
  reach. Write one `...SyncHttpError()` helper that maps each vendor's error shape to a
  sentence, and call it from every request.


## PHPDoc / JSDoc convention
**Every function gets a docblock — PHP in `functions`, JS in the `js` field.** A `/** ... */` block above the signature: a one-line summary, then `@param {type} $name description` for each argument and `@return {type} description`. WaSQL harvests these to build its documentation, and they make the fields self-explanatory. Prefer this over loose `//` comments for describing what a function does (inline `//` notes inside the body are still fine). Keep section-separator comments (`//--Members--`) — put the docblock below the separator, above the function. Mark an internal helper to leave OUT of the generated manual with an `@exclude` tag (`/** @exclude - excluded from the manual */`).
```php
/**
 * Build the "Stay Connected" cards for the current ward.
 *
 * @param array $bishopric Bishopric records (from commonGetBishopric()); used to find the bishop's email.
 * @return array Connect-card arrays; empty when nothing is configured.
 */
function indexGetSiteConnections($bishopric){ ... }
```
```js
/**
 * Add dropped/selected files to the pending upload and re-render the list.
 *
 * @param {FileList} files Files from the input change or a drop event.
 * @return {void}
 */
function indexActivityAddFiles(files){ ... }
```

---

## Core function naming — prefix by the file it lives in (convention, 2026-09)
New functions added to a WaSQL **core** file are prefixed with that file's name: `common.php` → `common*`, `wasql.php` → `wasql*`, `database.php` → `database*` (its short aliases like `getDBRecord` stay), etc. Makes it obvious at a call site which core file owns a helper. Applies going forward — existing functions are **not** retro-renamed.

## IP firewall — shared `blocked_ips.db` (core, 2026-09)
A request-level firewall lives in `php/common.php` (functions `commonBlockedIps*`) and is invoked once from `php/index.php`, right after `user.php` loads:
```php
commonBlockedIpsCheck();   // 403s a blocked/probing client before any page work
```
**Storage:** a per-server SQLite file at `getWasqlPath('blocked_ips.db')` (WaSQL root). It is **gitignored** and never committed — each server keeps its own. `commonBlockedIpsDb()` **auto-creates** the file (empty, schema only) on the first non-allowlisted request and ensures the schema on every open; SFTP a prebuilt db in to seed it with a known list. Two tables: `blocked_ips` (dedup/lookup — `ip_addr` UNIQUE, `reason`, `pattern`, `source` = first site to flag it, `last_source`, `hit_count`, `active`, `first_seen`, `last_seen`, `notes`) and `blocked_history` (append-only event log for charts — `event` is `flagged` or `blocked`, plus `pattern`/`source`/`request_uri`/`created_at`).

**Behavior (all fail-open — a missing/locked/broken db, or a non-writable root, never breaks a request):**
- **On by default.** Force off entirely with `$CONFIG['blocked_ips']=0` (also `false`/`off`/`no`) in `config.xml`.
- **Logged-in users are never firewalled** (`isUser()` short-circuit) — protects admins from a shared-list false positive.
- Allowlist: loopback, RFC1918/reserved ranges, and `$CONFIG['blocked_ips_allow']` (space/comma list of exact IPs) are skipped entirely.
- The request path reads a **mtime-checked snapshot** (`php/temp/blocked_ips.snapshot`), not SQLite directly; `commonBlockedIpsFlag()` busts it on write.
- Probe detection (`commonBlockedIpsDetect()`): URI substring list (`xmlrpc.php`, `.env`, `.git/`, `wp-login`, `shell.php`, path traversal, …) + scanner User-Agents (`sqlmap`, `nikto`, …). Override the URI list per-site with `$CONFIG['blocked_ips_patterns']`. Ported from the swanprints `functions_common` firewall, trimmed of the false-positive-prone bare tokens (`cgi-bin`, `joomla`, `typo3`, `jenkins`, `wp-content` still in — watch slugs).
- Client IP: first valid `X-Forwarded-For` hop, else `REMOTE_ADDR` (matches swanprints; assumes a trusted proxy/CDN in front).

**Rebuilding the db** from a CSV export (`_cdate_utime,ip_addr,reason,user_agent`): `php blocked_ips_build.php [input.csv] [output.db] [source]` at the repo root (gitignored, not core). `blocked_ips_test.php` is a standalone harness for the `commonBlockedIps*` functions.

**Management UI:** backend admin → **System Maintenance → Blocked IPs Firewall** (`/php/admin.php?_menu=firewall`; files `php/admin/firewall_{functions.php,controller.php,body.htm}`, `case 'firewall':` added to admin.php's two fallthrough menu switches). Because the db is server-local, not per-domain, the admin backend (also core, also server-local) is the right home — the page opens the file through `commonBlockedIpsDb()`, the same path the firewall uses. It shows stat cards, a 30-day activity chart + top-patterns doughnut (chartjs JSON tags), a searchable/sortable/paged `blocked_ips` grid with per-row block/unblock + delete + inline notes, bulk unblock/delete, manual Add IP, an Event Log tab (`blocked_history`), and Purge-non-blocking / Prune-history maintenance. Any write calls `commonBlockedIpsFlush()` so the live firewall snapshot rebuilds. `firewall_test.php` at the repo root is its harness.

**"The firewall database is not available" after a deploy** — the file being present is not enough; `commonBlockedIpsDb()` returns `null` whenever the PDO *open* throws, and the admin notice now prints the real reason (`commonBlockedIpsLastError()`, also surfaced via `firewallDbInfo()['error']` / `['dir_writable']` / `['writable']`). Two usual causes: (1) **`pdo_sqlite` not installed** — `class_exists('PDO')` is true but `PDO::getAvailableDrivers()` lacks `sqlite`; `apt-get install php-sqlite3` + restart php-fpm. (2) **Parent dir not writable by PHP** — WAL mode creates `blocked_ips.db-wal` / `-shm` *next to* the db and any write needs a lock file there, so chowning just the copied `.db` isn't enough; the WaSQL-root directory itself must be writable by the web user.

**Not yet built:** auto-expiry of stale entries, CIDR matching.

## SEO, AEO & GEO baseline for every new site
**Terms:** SEO = Search Engine Optimization (rank in search results); AEO = Answer Engine Optimization (be picked as the direct answer: snippets, voice); GEO = Generative Engine Optimization (be cited in AI-written answers). AEO and GEO overlap heavily and build on SEO.

Verified against a real third-party SEO/AI audit run on a freshly-scaffolded site (apptly, 2026-09) that scored 54% (13/24) on default admin-UI stub content — every failure below is a real, common gap in a brand-new WaSQL site, not a hypothetical. **Treat this as a checklist to close out before calling a new site "done,"** the same way you'd check auth or responsive layout. All fixes are page/template-level (data + code), nothing in `php/`.

### The checklist
- [ ] `<title>` 40–80 chars, page-specific (not "Home")
- [ ] `<meta name="description">` 140–160 chars
- [ ] `<meta name="robots">`: `noindex` on private pages (optional elsewhere, since `index, follow` is the default; never `nosnippet`/`max-snippet:0` on public pages)
- [ ] `<meta name="author" content="...">`
- [ ] Open Graph: `og:title/description/site_name/url/type`, plus a **real, loading** `og:image` at **1200×630** with `og:image:width`/`og:image:height`
- [ ] Twitter/X: `twitter:card` = `summary_large_image` (not `summary`), `twitter:image` (not the legacy `twitter:image:src`), `twitter:title/description/site`
- [ ] JSON-LD `Organization` + `WebSite` (site-wide), `FAQPage` on any page that answers common questions, `BreadcrumbList` on any page with real hierarchy (category/product-style — skip it on a single flat marketing page, it isn't a real gap there)
- [ ] `/robots.txt`, `/sitemap.xml`, `/llms.txt` all resolve (not 404)
- [ ] `www` → bare host (or vice versa, pick one) actually redirects
- [ ] Missing pages return a real 404, not a 200 "page not found" (soft 404)
- [ ] No broken internal links; descriptive link text (no "click here", no unlabeled icon links)
- [ ] Main content is in the served HTML (200+ words on content pages) since many AI crawlers do not run JavaScript
- [ ] Images have `width`/`height`; scripts in `<head>` use `defer`/`async`; no `http://` assets; compression on
- [ ] Home page JSON-LD names the organization/person with `sameAs`; About and contact links present
- [ ] Articles show honest publish/update dates; real visitor questions as headings with a short direct answer

Verify with the backend Website Checker (`?_menu=website_grader`) or the wamcp `website_grade` tool. `llms.txt` is optional: Google Search does not use it.

### Title / description / robots / author — template functions + per-page data
Give the template's `functions` field real fallbacks (not `return '';`) so a page that never got custom SEO fields still passes, and fix the specific page's `_pages.title`/`meta_description` columns (these are plain columns, not something the PostEdit file mirror carries — see the self-heal pattern below for how to set them from code):
```php
// template functions — realistic fallbacks, not empty strings
function templateMetaTitle(){ global $PAGE; return strlen($PAGE['title']) ? $PAGE['title'] : 'Your Brand — What You Do, In Six Words'; }
function templateMetaDescription(){ global $PAGE; return strlen($PAGE['meta_description']) ? $PAGE['meta_description'] : 'A 140-160 character description of the product, written for a human, not stuffed with keywords.'; }
function templateMetaRobots(){ global $PAGE; return strlen($PAGE['meta_robots'] ?? '') ? $PAGE['meta_robots'] : 'index, follow'; }
function templateMetaAuthor(){ return 'Your Brand'; }
```
```html
<meta name="robots" content="<?=templateMetaRobots();?>" />
<meta name="author" content="<?=templateMetaAuthor();?>" />
```
A brand-new site's key page (usually `index`) typically still has the admin-UI default `title` ("Home") and an empty `meta_description` — fix those columns from the page's own controller, self-heal style, so it's correct on the very next request without a manual DB edit:
```php
global $PAGE;
if(trim($PAGE['title'] ?? '')==='' || $PAGE['title']==='Home'){
	$t='Your Brand — What You Do, In Six Words';
	$d='A 140-160 character description...';
	editDBRecord(array('-table'=>'_pages','-where'=>"_id={$PAGE['_id']}",'title'=>$t,'meta_description'=>$d));
	$PAGE['title']=$t; $PAGE['meta_description']=$d; //so THIS request's render is already correct
}
```

### Open Graph / Twitter — get the tag names right
The two most common mistakes: leaving `twitter:card` at `summary` (small thumbnail) instead of `summary_large_image`, and using the legacy `twitter:image:src` instead of `twitter:image` (some crawlers/audits don't recognize the `:src` variant at all — this is a real "missing tag" finding, not a false positive). Also: `og:image` **must actually load** — a broken/placeholder path (`/images/logo.svg` pointing at nothing) fails the check even though the tag is present, and it must be **1200×630** with matching `og:image:width`/`height` hints:
```html
<meta property="og:image" content="<?=templateMetaImage();?>" />
<meta property="og:image:width" content="1200" />
<meta property="og:image:height" content="630" />
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:image" content="<?=templateMetaImage();?>" />
```
No image-generation tool can produce the actual PNG — build a 1200×630 SVG (brand colors, logo mark, one line of copy) and hand it to the developer to convert/upload (a free tool like realfavicongenerator.net or any SVG→PNG converter works), same handoff pattern as a favicon.

### JSON-LD — Organization + WebSite site-wide, FAQPage where it fits
Site-wide, in the template's `functions` field, echoed once in `<head>`:
```php
function templateJsonLd(){
	$host=$_SERVER['HTTP_HOST'];
	$data=array('@context'=>'https://schema.org','@graph'=>array(
		array('@type'=>'Organization','@id'=>"//{$host}/#organization",'name'=>'Your Brand','url'=>"//{$host}/",'logo'=>templateMetaImage()),
		array('@type'=>'WebSite','@id'=>"//{$host}/#website",'name'=>'Your Brand','url'=>"//{$host}/",'publisher'=>array('@id'=>"//{$host}/#organization")),
	));
	return json_encode($data);
}
```
```html
<script type="application/ld+json"><?=templateJsonLd();?></script>
```
If a page already answers a handful of real questions (a marketing homepage's FAQ section is the common case), give it `FAQPage` schema built from the **same array** that renders the visible Q&A — two functions reading one data function, so the visible copy and the schema can never drift:
```php
function pageFaqItems(){ return array(array('q'=>'...','a'=>'...'), /* ... */); }
function pageFaqJsonLd(){
	$items=array();
	foreach(pageFaqItems() as $f){ $items[]=array('@type'=>'Question','name'=>$f['q'],'acceptedAnswer'=>array('@type'=>'Answer','text'=>$f['a'])); }
	return json_encode(array('@context'=>'https://schema.org','@type'=>'FAQPage','mainEntity'=>$items));
}
```
`BreadcrumbList` is for pages with real hierarchy (category → product); don't force it onto a flat single-page site just to check a box.

### `robots.txt` / `sitemap.xml` / `llms.txt` — each is its own `_pages` record with a `permalink`
Not framework-generated files — create each with `workon.php {alias} --new-page=NAME --permalink=llms.txt` or the admin UI, `_template` = the blank template, and a controller that sets its own `Content-Type` and `exit`s before any template wrapping happens:
```php
// robots — controller
header('Content-Type: text/plain; charset=utf-8');
echo "User-agent: *\nAllow: /\n\nSitemap: https://{$_SERVER['HTTP_HOST']}/sitemap.xml\n";
exit;
```
```php
// sitemap — controller. Build it from real data (every active/public record), not a hand-maintained static list.
header('Content-Type: application/xml; charset=utf-8');
echo '<'.'?xml version="1.0" encoding="UTF-8"'.'?'.'>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
echo "\t<url>\n\t\t<loc>https://{$_SERVER['HTTP_HOST']}/</loc>\n\t\t<priority>1.0</priority>\n\t</url>\n";
// foreach(...) additional <url> entries from the DB...
echo '</urlset>';
exit;
```
(Note the `'<'.'?xml ... ?'.'>'` string concatenation — a literal `<?xml ... ?>` in a page field trips CLAUDE.md gotcha 2b, the close-tag-truncates-the-field trap.)
```php
// llms — controller. A short markdown description + links to the pages that matter.
header('Content-Type: text/plain; charset=utf-8');
echo "# Your Brand\n\n> One paragraph describing what this is and who it's for.\n\n## Key Pages\n\n- [Home](https://{$_SERVER['HTTP_HOST']}/): ...\n";
exit;
```

### Gotchas found closing the checklist on Tally Ho (2026-10)
- **A new page's `title` column is its own NAME ("privacy", "login"), not blank.** A fallback written as `strlen($PAGE['title']) ? $PAGE['title'] : $default` therefore ships `<title>privacy</title>`. Treat a title that is empty, `Home`, or equal to `$PAGE['name']` (case-insensitive) as unset.
- **Keep the per-page title/description in the template's `functions` (a name => [title, description] map)** rather than in `_pages` columns: those columns are not carried by the PostEdit mirror, so a template map is the only place the copy lives in version-controlled files.
- **Noindex by default.** Only list public pages as indexable; make every login-gated app page `noindex, nofollow`, login/join `noindex, follow`, and force `noindex, nofollow` on any `isDBStage()` host so dev never gets indexed. The dev `robots.txt` should be `Disallow: /` (production gets the real rules; test the production branch by stubbing `isDBStage()` in a CLI harness).
- **Pages that reuse another page's helper must `loadDBFunctions('functions_common')` themselves** (a blank-template permalink page like `llms.txt` has no template that loads it).
- **One FAQ source:** a page function `{page}FaqItems()` renders the visible `<details>` list and `{page}FaqJsonLd()` builds the FAQPage schema; the template calls `{page}FaqJsonLd()` only if `function_exists()`.

### `www` / non-www canonicalization
Two different failure modes, and they need two different fixes:
1. **The host resolves to your app, but doesn't redirect.** Fix in the template, first thing evaluated (before `<!DOCTYPE`), as its own PHP island so it can `header()`+`exit` before any output:
   ```php
   function templateCanonicalRedirect(){
   	$host=$_SERVER['HTTP_HOST'] ?? '';
   	if(stripos($host,'www.')!==0){return;}
   	$scheme=isSSL() ? 'https' : 'http';
   	header("Location: {$scheme}://".substr($host,4).$_SERVER['REQUEST_URI'],true,301);
   	exit;
   }
   ```
   ```html
   <?php templateCanonicalRedirect();?>
   <!DOCTYPE HTML>
   ```
2. **The host doesn't resolve to your app at all** — it hits WaSQL's own bootstrap error ("Configuration Error: missing dbname attribute in config.xml for '{host}'") *before* any template/page code runs, because the host-to-site registry has no entry for the `www` variant. No page-level fix reaches this — it needs a `www` alias added wherever that host lookup lives, or an Apache-level redirect in front of it. Recognize this failure by curling the `www` host directly: a WaSQL "Configuration Error" page (not your site's own 404/error handling) means it's registry-level, not code-level — hand it to the developer rather than chasing it in page code.

## PWA: installable app + offline queue (verified 2026-10, Tally Ho)
Everything lives in the DB; no core files. Four `_pages` records (template 1 = blank, so nothing wraps the output) plus the template's `js`/`css`/head:
- **`manifest`** page, **permalink `manifest.webmanifest`** (a page's `permalink` is a live route, so a dotted name works like `sitemap.xml`). Controller builds an array, `ob_end_clean()` loop, `header('Content-Type: application/manifest+json')`, `echo json_encode(...)`, `exit`. Needs `name`, `start_url`, `display:standalone`, and 192 + 512 PNG icons (one `purpose:maskable`) to pass Chrome's installability check. Verify with CDP `Page.getInstallabilityErrors` (empty list = installable).
- **`sw`** page, **permalink `sw.js`** (must be served from `/` so its scope is the whole site). Controller echoes the JS from a **nowdoc** (`<<<'X'`, so `$` and quotes are literal) with `Content-Type: text/javascript`, `Cache-Control: no-cache`, then `exit`. Never put a literal php close tag inside the JS.
- **`pwa_icon`** page: PNGs stored as base64 in the page's `functions` field (`function pwaIconData(){return array('192'=>'...');}`), controller picks `$PASSTHRU[0]`, decodes, streams with `Cache-Control: public, max-age=604800`. Render the SVG to PNG by screenshotting it in the debug Chrome over CDP (`Page.captureScreenshot` with `clip`, `Emulation.setDefaultBackgroundColorOverride` alpha 0 for transparent "any" icons). A maskable/apple-touch icon needs a full-bleed opaque background with the art inside the central ~80% safe zone.
- **Template head:** `<link rel="manifest">`, `apple-touch-icon` (iOS ignores manifest icons), `apple-mobile-web-app-capable`, `theme-color`. **Template `js` field** carries the page-side code (SW registration, IndexedDB queue, install prompt) and is bundled into the `/w_min/` JS for every page.
- **Offline add pattern:** the SW network-first caches only the `/add` navigation (and wipes it when a request carries `_logoff`); other pages fall back to a small offline page. The form's submit handler `fetch`es a JSON endpoint (`/add/sync`); on a network failure / 401 / 5xx it stores the fields + `File` blobs in IndexedDB (blobs store fine) and the SW replays them (`sync` event, a `message` from the page, `online`, and a 30s timer; iOS has no Background Sync so the page triggers it). **The endpoint must be idempotent:** the client sends a UUID `client_uid`, the server stores it on the row and answers `{ok:true,dupe:true}` for a repeat. Send an `owner` token (`userId:householdId`) and answer **409** if it does not match the logged-in session, so a queue never leaks into another account on a shared phone.
- **Never drop an upload silently:** have the endpoint return `receipts_sent` / `receipts_saved`; if sent > saved keep the queued item (flagged) and let a retry re-attach files to the existing row.
- **`w_min` bundle URLs do not change when their content does** - a stale-while-revalidate SW will serve old JS for one extra load. Use **network-first** for `/w_min/*` (cache only as the offline fallback) and bump the SW `VER` constant when the worker's cache layout changes.

### Gotchas found building it
- **A form control named `id` shadows `form.id`.** `form.id` returns the `<input name="id">` element, so `form.id === 'x'` is never true. Use `form.getAttribute('id')`. (Same for `name`, `action`, `method`, `submit`.)
- **CDP "offline" only affects the page target, not the service worker.** To test offline faithfully, also attach to the `service_worker` target from `/json` and call `Network.enable` + `Network.emulateNetworkConditions {offline:true}` on it; the worker's network comes back a little after you lift it.
- **`setView($name)` is cumulative and the `default` view still renders** - a non-default view needs `setView($name,1)`, otherwise the default view runs too and trips on variables it never got.
- **`_cron` columns differ per site** (`groupname` exists on clickbooks, not tallyho) - an `addDBRecord` into a column that is missing fails silently. And do not auto-create `_cron` rows from page code; the developer sets the real crons up by hand.
- **Chart.js v2 has no `horizontalbar` type** (only `horizontalBar`) and wacss's first-pass builder passes `data-type` straight through, so `data-type="horizontalbar"` throws and the chart stays blank. Use `bar`.
- **PostEdit renames a mirrored file's extension to match its content** (`.html` becomes `.php` when the field starts with a php island) on the next full re-sync.

## Household-app patterns learned on Tally Ho (verified 2026-10)
- **Spending "parts" for splits.** Keep `expenses` as one row per payment and put splits in `expense_splits (expense_id, category_id, person_id, amount)`. Every report/budget/challenge query reads a derived table instead of `expenses`: unsplit expenses count whole (`NOT EXISTS` split) and split ones count as their split rows (`UNION ALL`). One helper builds it (`tallyhoPartsSql($hid,$from,$to)`), so adding splits later never needs a report rewrite. Validate that the parts add up to the total before saving; set the expense's own category to the largest part so list views still show something.
- **Budget rollover = carry computed on read, not stored.** Store only the monthly base amount plus a `rollover` flag; effective budget = base + `max(0, last month's effective - last month's spent)` recursing back (cap ~6 months) only while the previous month's flag is on. Overspending never reduces next month.
- **Per-person budgets** are the same `budgets` table with `person_id`; spent filters the parts by person.
- **Idempotent reward jobs.** Month-end XP, challenge wins and goal XP all go through `AwardXpOnce(person, event, points, ref_table, ref_id)` (an `xp_events` row is the dedupe key, e.g. `ref_table='mh202609'`, `ref_id=category`). The same function then runs from a cron page AND as a lazy catch-up when someone opens the page, so rewards never depend on a cron being set up. XP/badge helpers must take an explicit household id (cron has no login/session).
- **Challenges are evaluated live from data** (log-days, category cap, category-free, total cap) and only their final status + a one-time `awarded` flag are stored.
- **Bank CSV presets:** detect by header signature (longest full match wins), map by header NAME per preset, and carry a `sign` rule (negative / positive / either) because every bank shows spending differently. Rows that are deposits/payments/credits are "skipped", not "errors". Wells Fargo exports have NO header row - detect the shape and synthesize headers.
- **Never let imported history steer live UX** (quick-add category chips rank by recent, hand-entered usage only: `import_batch_id=0` and last ~120 days).
- **Receipt thumbnails:** GD (`imagecreatefromstring`, honour EXIF Orientation for JPEG), cache beside the original in a `thumbs/` folder when writable, and return an inline-SVG placeholder tile for PDF/HEIC/unreadable files. Serve them through the same authorization-checked page as the original.
- **Mascot/logo art as data:** SVG states are generated once (Python) and stored base64 in a page's `functions`, served by a tiny controller with a long `Cache-Control`. Outline logo text with `fontTools` (`SVGPathPen` + `TransformPen`) so no live fonts are needed; render a 1200x630 PNG through the debug Chrome for `og:image`.
- **A dead PostEdit watcher silently stops syncing**; the next `workon` re-download overwrites local files with the old DB versions (the pre-wipe copy is `postEditFiles/{alias}_bak`). Check the process exists after every restart.

## Admin /manage + invoice billing pattern (Tally Ho, modeled on scribley/3dprintster; verified 2026-10)
- **Shell + AJAX partials:** `/manage` renders a sidebar shell; each section is a `<view:>` loaded into `#manage_content` via `wacss.nav` links (`data-nav="/t/1/manage/{section}"`) and mutating forms via `wacss.ajaxPost(this,'manage_content')` posting to `/t/1/manage/{action}`. One data function per section (`manageSectionData`) feeds both the full page and the partial. Gate with `isUser()` then `isAdmin()` (utype 0).
- **Charts in partials:** build `<chartjs>` JSON-form tags in PHP and call `buildOnLoad("wacss.initChartJsBehavior();")` in the view so an AJAX-injected section draws them.
- **Settings table, not code:** a `site_settings (name, value)` table plus one defaults map (default, description, group, min, max) drives both the form and the validation. Prices, billing rules AND product limits (invite caps, upload sizes) live there. Read with a per-request-cached `tallyhoSetting($name)`.
- **Per-household invoices:** `invoices (household_id, amount, due_date, status, sent_count, reminders_sent...)`, billing columns on `households` (billing_status trial/active/lapsed, next_invoice_date, price_override, billing_email/phone) and `plan='comped'` for free households. A daily idempotent cron issues invoices (only when `next_invoice_date` arrived AND nothing is open), sends weekly overdue reminders, and flips a long-overdue household to `lapsed`. Money is collected outside the app: the invoice email/text carries Venmo (`venmo.com/{handle}?txn=pay&amount=&note=`) and PayPal (`paypal.me/{handle}/{amount}`) links, and the admin marks it paid.
- **Pause = read-only, never delete:** gate it in ONE place (`tallyhoCan('add')` returns false for a lapsed household) so every add path (form, sync endpoint, import, bills, goals) obeys it; viewing, exporting and paying stay open. Show a banner on every page.
- **Billing is OFF by default** (`billing_enabled=0`); switching it on backfills `next_invoice_date` to at least 14 days out so existing households get notice first.
- **Traffic logger for PUBLIC visitors only** (skip signed-in users, assets, art, manifest/sw, cron pages, POSTs); store session id, referrer, user agent, IP, path and the spider name from `isSpider($agent,1)`; bucket per local day with `CONVERT_TZ(_cdate,'+00:00',offset)` using the offset computed in PHP (no MySQL timezone tables needed). Say so in the privacy policy.
- **Admin usage queries need no household context:** write them as explicit SQL (the app's household-scoped helpers return nothing for an admin with no membership).

- **Splits: let the user enter the OTHER parts and compute the main one.** For a mixed purchase (Walmart: groceries + hygiene + medicine + tax) ask for the total, the MAIN category, then the other categories' amounts; the main part is `total - sum(others)`. It is faster than making someone enter every part and balance them. Store the main remainder as a normal split row, file the expense under the main category, and treat "everything went to one other category" as a plain expense. Reject an "others exceed the total" or "amount with no category / no main category" case with a plain message, and show the remainder live in JS ("Groceries keeps $77.50").
- **A column created too narrow is a latent bug:** `VARCHAR(12)` for a value like `new_household` (13 chars) fails with "Data too long" only when that value is first used. Size enum-ish columns generously, and make the self-heal read the REAL type (`SHOW COLUMNS ... LIKE`) because `getDBFieldInfo()` does not reliably expose a length.
- **Two invite kinds on one table:** `invites.kind` = `join` (add me to YOUR household) or `new_household` (a referral: the recipient gets their OWN household and owns it; the inviting household is stored as `households.referred_by`). Reuse the same code/link/sender; only the wording and the join step differ. Let any member who can add send referrals (not just owners), switchable from /manage settings.

- **Sign a new account in immediately.** Don't send someone to a login screen right after they create an account (a real user was lost on a "Welcome back" page). From page code, after `addDBRecord` into `_users`, call `userSetCookie(getDBRecord(array('-table'=>'_users','_id'=>$uid)))`: it is the same call WaSQL's own login uses, sets the `WASQLGUID` cookie and `$USER`, and works inside a controller before any output (no core change). Then redirect to the app with a welcome flash; keep the old "sign in" redirect only as a fallback when `isUser()` is still false.

## Raw output, views and dates: lessons from the Arcade Drop build (verified 2026-11)
- **Non-HTML endpoints** (json, svg, file downloads, a raw html frame): request them through the blank template, `/t/1/page/action`, then `header(...); echo ...; exit;` in the controller. Doing this under the normal template risks the head being emitted first.
- **Views opened with `setView()` see the controller's variables directly** (`<?=$subscribeForm;?>`). Views called through `renderView`/`renderEach` only see `$params` (or the alias). With `renderEach('row',$rows,array('-alias'=>'row','tok'=>$x))`, extra non-dash options are merged into each row as `$row['tok']` (there is no `$params` once you alias).
- **New pages come from `workon.php {alias} --new-page=NAME`** (see `postedit.md`). Edit the seeded files; writing the body to a new `.php` file leaves two body files for one field. The seeded controller has no login check.
- **New pages need a watcher restart to be mirrored** (kill the postedit pid, rerun `workon.php {alias} --no-filter --browse`), and `workon --browse` re-downloads everything, so make sure edits have synced first.
- **The server clock may be UTC.** Anything keyed to a calendar date (releases, "today") must use an explicit timezone helper (`new DateTime('now',new DateTimeZone(...))`) and compare against a PHP-built date literal, not `CURDATE()`/`date()`; otherwise "Friday morning" content appears Thursday evening for US users.
- **Page `js`/`css` edits are re-bundled automatically** (`/w_min/minify_*.js?v=` changes); check the served bundle with curl instead of assuming `clearmin` is needed.
- **A literal close tag inside a docblock** (`@usage <?=foo();?>`) truncates a PHP field just like code does. After writing a PHP page field, `grep -c '?>' file` must be 1.
- **Embedding untrusted/third-party html (games):** serve it from its own route with `Content-Security-Policy: sandbox allow-scripts; default-src 'none'; script-src 'unsafe-inline' 'unsafe-eval'; connect-src 'none'; ...` and embed with `<iframe sandbox="allow-scripts" allow="gamepad *; autoplay *; fullscreen *">` (never `allow-same-origin`). Talk to it only with `postMessage`, and only trust `e.source === frame.contentWindow`. Focus must be requested again on the frame's `load` event.
- **Driving the debug Chrome from scripts:** a tab opened with `/json/new` can be a background tab where `requestAnimationFrame` stops; call `Page.bringToFront`. File inputs: `DOM.setFileInputFiles`.

## Site libraries (`_extras`, backend `?_menu=extras`)

A site can register its own css/js library at a fixed version. WaSQL stores a copy in the site's `_extras` table and uses it wherever that name is loaded (`minifyJsFile('quill')`, `minifyCssFile`, `loadExtrasJs`, `loadExtrasCss`). With no active row, the copy in `wfiles/{js|css}/extras` is used.

- The backend always uses the shipped copies, so a site can't break its own admin pages.
- The page shows new versions (jsDelivr) and known vulnerabilities (OSV.dev). Nothing updates until an admin clicks Update; one older version is kept for rollback. Update refuses a new version that has a known vulnerability when the current one has none.
- To add one, search by name or purpose, or paste a link. WaSQL picks the version and file; "Use a different version or file" changes them.
- JS must be a browser (umd/iife) build. An ES module stops the whole bundle from running, so it is refused.
- Only css and js. PHP extras stay in `php/extras` and are listed there for information.
- Shipped libraries and their versions are listed in `php/schema/extras.json`. Update it when a shipped file changes. `"action":"retire"` means the file is going to be removed.
- `php wasql_extras.php` (dry run) and `--apply` copy retiring libraries into the sites that use them. Run it on every server before pulling a release that deletes them.
- Core lookup: `wasqlGetExtra($name,$type)` in `php/wasql.php`.
- **Shipped libraries, Actions column:** js/css rows have a button that registers a newer version on this site only (newest in the same major line, else the newest with a warning). PHP rows have **Copy update prompt** instead: those files are shared, tracked by git, and hold our own PHP 8 fixes, so they are only updated in the repo. Betas are never offered.
- **`php/schema/extras.json` flags:** `custom` = our copy has our own changes (no button), `patched` = OSV ids fixed by hand in our copy (not counted, no button), `use_instead` = name of the library that replaces it.

## Okta login (OpenID Connect; OKTA and OKTA+LDAP)
`php/extras/okta.php` signs people in with OpenID Connect; `userOktaAuth()` in `php/user.php` matches them to `_users`. SAML (SimpleSAMLphp) was removed 2026-12-26.

**Set up:** in Okta, create an app integration: *OIDC - OpenID Connect*, type *Web Application*, and assign people to it. Then in the backend's Configuration > User Authentication pick OKTA or OKTA+LDAP and fill in:
| Setting | Value |
| --- | --- |
| `okta_metadata_url` | `https://{org}.okta.com`, or `https://{org}.okta.com/oauth2/default`. A full `.well-known` URL also works |
| `okta_client_id`, `okta_client_secret` | From the Okta app |
| `okta_redirect_uri` | An https page on the site, exactly as entered in Okta's sign-in redirect URIs. Use the same host name people browse to, or the session cookie is lost |
| `authldap_admin` | Usernames that become admins (also used without LDAP) |

- **Every page needs a login** when Okta is on: visitors are sent to Okta. Ajax calls and js/css bundles are not redirected.
- **Matching:** username first, then email if exactly one user has it and Okta hasn't marked it unverified. New people are added with `utype` 1. Existing users keep their username, password, `active` and admin level; removing a name from `authldap_admin` does not demote them.
- **OKTA+LDAP:** the service account looks the person up by `mail` or `samaccountname`. LDAP values win, so the username is the LDAP one. Someone disabled in LDAP is refused.
- Profile and LDAP values are copied once per sign-in, not on every page.
- `?_logoff=1` and `?_logout=1` sign out of the site, not of Okta. After 15 seconds the next page view signs the person back in if their Okta session is still open.
- A failed sign-in shows the reason in `$_REQUEST['_login_error']` and the user log.

## Common scenarios (copy-paste starters)

**Create a new page:** create the page record via the WaSQL web interface → "work on {alias} {page}" (`php workon.php {alias} {page}`, which starts the watcher via `php postedit/postedit.php {alias}` — see `postedit.md`; do NOT use `p.bat`, it's unreliable when launched via `Start-Process`) → edit the generated files in your IDE → changes auto-sync back to the DB.

**Display data:**
```php
// controller:
$users = getDBRecords(['-table' => 'users', '-limit' => 10]);
// body:
<?=renderEach('user_card', $users, 'user');?>
<view:user_card><div class="user"><?=encodeHtml($user['name']);?></div></view:user_card>
```

**Form (recommended — `addEditDBForm` auto-processes):**
```php
// functions:
function pageAddEdit($id = 0){
    $opts = ['-table'=>'users','-fields'=>getView('form_fields'),
             'name_options'=>['required'=>1], 'email_options'=>['required'=>1,'inputtype'=>'email']];
    if($id > 0){ $opts['_id'] = $id; }
    return addEditDBForm($opts);
}
// body:  <view:form><?=pageAddEdit($id);?></view:form>   (build forms from the body — see getView gotcha)
```

**Form (manual processing):**
```php
// controller:
if($_REQUEST['action'] == 'save_user'){
    $result = addDBRecord(['-table'=>'users','name'=>$_REQUEST['name'],'email'=>$_REQUEST['email']]);
    if(isNum($result)){ $success='Saved'; setView('success'); }
    else{ $error=$result; setView('error'); }
}
```

**Logged-in check:**
```php
global $USER;
if(!isUser()){ setView('login_required',1); return; }
$userName = $USER['firstname'];
```
- **`$USER` already IS the current user's full `_users` record** — every column is on it (`_id`, `username`, `email`, `firstname`, `lastname`, `utype`, `perms`, custom cols…). **Never re-fetch the logged-in user** with `getDBRecordById('_users',$USER['_id'])` / `getDBRecord(['-table'=>'_users','_id'=>$USER['_id']])` — read the field straight off `$USER`.
- **JSON columns decode into a sibling `*_ex` array on the same record** (`perms`→`perms_ex`, `data`→`data_ex`, `meta`→`meta_ex`). Prefer the `_ex` variant; if it isn't populated yet, decode once and cache it back onto the global so later reads reuse it — don't build a separate static cache or query the DB:
  ```php
  function commonUserPerms(){
    if(!isUser()){return array();}
    global $USER;
    if(!isset($USER['perms_ex'])){ $USER['perms_ex']=decodeJSON($USER['perms']); }
    return $USER['perms_ex'];
  }
  ```
  Writing back to a JSON column still targets the raw column (`perms`), not `perms_ex` (see CLAUDE.md gotcha #7).

**URL routing:**
```php
global $PASSTHRU;
switch(strtolower($PASSTHRU[0])){
    case 'edit': $rec = getDBRecord(['-table'=>'items','_id'=>$PASSTHRU[1]]); setView('edit_form',1); break;
    case 'list': $items = getDBRecords(['-table'=>'items']); setView('item_list',1); break;
    default:     setView('default'); break;
}
```

**AJAX nav:**
```html
<a href="#" data-div="content" data-nav="/t/1/page/list" onclick="return wacss.nav(this);">Load List</a>
<div id="content"></div>
```
