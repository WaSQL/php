# Security Scanner — page-code security checks

A read-only, heuristic scanner for **site page code** (not core). It reports places where request data reaches a dangerous sink. Most real WaSQL holes live in page code, so this is the cheapest way to find them.

The engine is one PHP file, **`php/admin/security_functions.php`**, and it has two front ends:

| Front end | Scans | How |
|---|---|---|
| **Backend menu**: Development Tools → Diagnostics & Server → **Security Scanner** (`/php/admin.php?_menu=security`) | This site's own `_pages` (controller, functions, body) and `_templates` records, read straight from its database | Click **Scan Site Code**. Results appear in High / Medium / Low tabs, with an edit link per finding and a **Fix with AI** tab. |
| **CLI** `wasql_seccheck.php` (repo root) | PostEdit mirror files (`postedit/postEditFiles/{alias}/...`) or any folder or file | `php wasql_seccheck.php ...` (no DB or WaSQL bootstrap needed) |

The backend files are `security_controller.php` (thin, routes on `func`), `security_body.htm` (views) and `security_functions.php` (engine + UI + AI prompt). The menu is registered in both `_menu` case lists in `php/admin.php` and in `php/admin/topmenu_body.htm`.

## CLI usage
```
php wasql_seccheck.php                          # every mirror alias (skips *_bak)
php wasql_seccheck.php byuward byustakes        # specific aliases
php wasql_seccheck.php --path=some/folder       # any folder or single file
php wasql_seccheck.php byuward --min=medium     # hide low
php wasql_seccheck.php --types=sqli,exec        # sqli,xss,exec,include,redirect
php wasql_seccheck.php --summary --min=high     # per-alias counts only
php wasql_seccheck.php byuward --format=json    # or csv
php wasql_seccheck.php --include-bak            # also scan *_bak folders
```
Exit codes: `0` means nothing was found at or above `--min`, `1` means findings were reported, and `2` means a usage error. A full run over every mirror alias takes under a minute.

## What it tracks
- **Sources.** These are `$_REQUEST`, `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES`, `$PASSTHRU[n]`, and the `$_SERVER` keys `HTTP_*`, `REQUEST_URI`, `QUERY_STRING`, `PHP_SELF` and `PATH_INFO`.
- **Scopes.** All fields of one page or template are analysed together, but variables are tracked **per function**: each named function is its own scope, and top-level code (controller, body, template) shares one scope. `global $x` inside a function maps `$x` back to the top level, and a function's parameters belong to that function. So `$ext` validated in one function no longer hides a raw `$ext` in another.
- **Taint.** Taint follows `$x = ...` assignments, `foreach($_REQUEST as $k=>$v)`, and arguments passed to functions defined in the same record. A value passed *into* a non-string-shaping call (`getDBRecord(...)`, `isNum(...)`, a page helper) is assumed not to come back out raw. `trim`, `str_replace`, `substr`, `getFileExtension`, `pathinfo`, `basename` and similar string functions do pass it through. Ternary conditions and array subscripts (`$row[$i]`) don't propagate.
- **Not user-controlled:** `$_FILES[..]['tmp_name'|'error'|'size']`, because PHP fills those in. Only `name` and `type` come from the client.
- **sqli.** It flags request data concatenated or interpolated into SQL text, and request data in the value of `-where`, `-filter`, `-order`, `-query`, `-fields`, `-group`, `-having`, `-limit`, `-offset` or `-search`. **Dashless filter keys (`'name'=>$_REQUEST['name']`) are not flagged**, because core `getDBWhere()` escapes them.
- **xss.** It flags request data in `<?=...?>`, `echo` or `print`, or concatenated or interpolated into an HTML string, when it isn't wrapped in `encodeHtml()`, `htmlspecialchars()`, a cast, or a similar function.
- **exec / include / redirect.** It flags request data reaching eval, include/require, shell functions, `unserialize`, file I/O or `extract`. It also flags `includePage()`/`loadDBFunctions()`, and `header('Location: ...')`.
- **auth.** This check flags two things:
  - A record with high or medium exec, include or raw-SQL findings and **no access check anywhere**. An access check is `isUser()`, `isAdmin()`, a `*HasPerm*()`/`*Require(Admin|Login|User)*()` call, `$USER['_id'|'utype']`, `userLoginForm()`, or `setView('login'|'no_access')`. It's reported once, on the controller.
  - **`$USER[..] = ...` inside an `if()`/`elseif()`/`while()` condition**: an assignment where a comparison was meant, so the check always passes.
- **Raw SQL statement.** A request value keyed `sql`/`query`/`statement` that is handed to a function is reported where it enters. It's high on a page with no access check, and low (an intended admin console?) when the page checks access.
- **Commands.** WaSQL's own runners `cmdResults()`, `cmdResults2()`, `streamCmdResults()` and `evalPythonCode()` count as exec sinks. `escapeshellarg()`/`escapeshellcmd()` count as sanitizers. For file functions (`file_put_contents`, `setFileContents`, `fopen`, `unlink`, `move_uploaded_file`...), only the **path** argument is checked, not the data written.
- **mailheader.** It flags request data in the `from`, `subject`, `to`, `cc`, `bcc` or `reply-to` value of a sendMail-style options array (one with at least two of to/from/subject/message, on a page that calls `sendMail`/`commonSendMail` or renders `_sendmail`). A line break there lets a visitor add headers or recipients. Since bug #97 (2026-11-28), core `sendMail()`/`sendSMTPMail()`/`wasqlMail()` strip line breaks from these values centrally via `commonMailSanitizeParams()`. The check stays on because servers running an older core are still exposed, and the page should validate addresses with `isEmail()` anyway. Values wrapped in `str_replace`/`preg_replace` or a helper function, or checked with `isEmail()`, are not flagged.

## Severity
- **high** means the input reaches the sink directly, or through a variable assigned straight from a source. For xss, this applies to direct sources only.
- **medium** means the taint flows in through a function parameter, or a request-derived variable is echoed into HTML.
- **Validation the scanner recognises:**
  - `isNum`, `in_array`, `preg_match`, `isEmail`, `switch`, and `if(!isset($allowed[$x]))` on a variable
  - comparing a variable against a non-empty literal (`$ext=='stl'`)
  - `array_filter($x,'isEmail')`
  - a **negated rejection on the request expression itself**, `if(!preg_match('/^[a-z0-9]+$/',$_REQUEST['id'])){...return}`, followed by `$id=$_REQUEST['id']`. A positive `if(isNum($_REQUEST['id'])){...}` only covers its own block, so it doesn't count.
- **Helper chains.** Taint follows calls through any number of helper functions. A helper parameter that every caller feeds only validated or cleaned values counts as validated inside the helper too.
- **low** means one of these:
  - the variable is validated elsewhere in the same function (`isNum`, `in_array`, `preg_match`, `switch`, `if(!isset($allowed[$x]))`...)
  - the variable is escaped or validated in place in the same function (`$x=addslashes($x)`, `$x=(int)$x`, `$x=preg_replace('/[^a-z0-9-]/','',$x)`)
  - the variable is built only from such validated or cleaned values
  - the variable also holds non-request data in the same function
  - it's a Host header
  - it's a redirect

  **Low is "go look", not "safe".** Validation elsewhere on the page may not cover the flagged path.

## Marking reviewed false positives: `seccheck:ok`
Put `seccheck:ok <reason>` in a comment on the flagged line or the line above (`//seccheck:ok (int) cast by caller`, or `<!-- seccheck:ok ... -->` in HTML). The finding is then skipped and counted as "marked seccheck:ok" in the CLI total and on the backend page.
- Only mark lines that a person or AI has actually checked.
- The "Fix with AI" prompt asks the assistant to add these comments when it confirms a false positive, so rescans don't keep showing the same reviewed lines.

## Fix with AI
The backend's **Fix with AI** tab (`securityAIPrompt()`) builds a copyable markdown prompt containing:
- the counts
- WaSQL-specific fix rules (`isNum`/cast for ids, dashless keys or `databaseEscapeString()` for strings, `in_array($f, getDBFields($table))` for column names taken from the URL, `encodeHtml()` for output, and no core edits)
- every high and medium finding grouped by record, with file, line, variable, origin and the code line
- a capped list of low findings for review

It mirrors the Website Checker's Fix with AI tab.

## Limits
- Within one scope, analysis is flow-insensitive: validation anywhere in the function counts, even after the flagged line (hence "low = go look"). The top-level scope (controller + body) can be large.
- It doesn't follow `functions_common` across pages.
- Stored XSS (DB data echoed unescaped) is out of scope.
- It's heuristic, so expect some false positives.

## Tuning history
- **2026-11-28, clickbooks review.** An AI fixed the clickbooks findings and reported back. That led to these changes:
  - Added the `mailheader` check: the contact form's `'from'=>"... {$_REQUEST['name']} <{$_REQUEST['email']}>"` was missed.
  - In-place cleaning (`$slug=addslashes($slug)`) now counts.
  - `$_FILES` `tmp_name` is no longer treated as user input.
  - Variables are now scoped per function. This fixed name collisions such as `$lang` in two functions, and stopped a guard in one function from hiding a real hole in another (e.g. the byuwards attachment upload keeps the client's file extension).
  - `isset()` only counts as validation in its negated allow-list form.

- **2026-11-28, localhost review.** The AI fixed the localhost findings and reported what the scanner missed or over-rated. Changes made:
  - adb shell injection: `cmdResults` was added as a sink, and taint now follows multi-hop helpers.
  - fmq/sandbox/adb had no login check: added the new `auth` check.
  - blog's `$USER['_id']=$post['_cuser']`: added the assignment-in-condition check.
  - fmq/db/sql raw SQL: added the raw-SQL rule.
  - 3dprints false positives: literal comparisons, array subscripts in assignments, and path-only file arguments.
  - BlogSmart permalink: added `'...'='{$x}'` SQL detection.
  - The fixed code's own patterns are now recognised (negated request guards, header stripping in assignments, `array_filter(...,'isEmail')`, `(string)` casts, validation passed down helper chains), so the fixed localhost scans clean.
- **2026-11-28, byuwards review.** Changes made:
  - Casts on a parenthesised expression (`(int)($PASSTHRU[2] ?? 0)`) are now recognised. These caused about 33 false SQL findings.
  - Islands are found by a **string-aware PHP block finder**. A `'<?xml ... ?>'` string in a large functions field used to hide everything after it, which is why `hegroupsImport` was missed.
  - Added WaSQL file helpers as path sinks: `getCSVRecords`, `getCSVFileContents`, `processCSVLines`, `pushFile`, `includeFile`, `readXML`...
  - Findings on `$_REQUEST['x_abspath'|'_path'|'_webpath']` now explain the upload-key trap.
  - XSS on pages that send `Content-Type: text/plain`/JSON/CSV is now low.
  - The index from a `foreach($_FILES[..]['name'] as $i=>...)` loop is no longer tainted.
  - An allow-list `preg_replace` may now replace with `'_'` as well as `''`.
  - `$x=basename($x)` makes `$x` safe as a file name (path contexts only).
  - Core bugs #98 and #99 (request-chosen upload callback, and request-chosen upload directory with any extension, reachable without login) were found during this review.
- **2026-11-28, byuwards rescan.** Changes made:
  - Unconditional in-place cleaning (`$id=(int)$id;` at the top level of the function, before the use, in the same field) now **drops** the finding; cleaning inside an if/case/loop only lowers it to low.
  - Added the `seccheck:ok` suppression.
  - 3-argument `preg_match($re,$x,$m)` now counts as a guard.
  - `foreach($_REQUEST as $k=>$v)` with a checked `$k`: `$v` is low when the same function also checks `$_FILES` (a real upload), and capped at medium when only the key name is checked.
  - The text/plain/JSON downgrade now applies only when the header is sent unconditionally at top level, because a JSON `case` in portal had silenced every XSS on that page.
- **2026-11-28, byustakes review.** Every high and medium finding was real, and the rescan came back clean with 18 lines marked `seccheck:ok`. Two gaps were fixed:
  - SQL detection now covers `>`, `<`, `>=`, `<=` before a quoted value (`"{$field} > '{$esc}'"`), which were missed in a filter builder.
  - Plain-text detection now also works **per view**: a controller `case` that sends a text/plain/JSON/CSV `Content-Type` and calls `setView('x')` makes only `<view:x>` plain text (llms pages).
- **2026-11-28, tallyho review.** All 5 findings were real but minor, all from the Host header. A variable **copied from** `$_SERVER['HTTP_HOST']` (`$host=$_SERVER['HTTP_HOST']`) is now rated low with the Host-header explanation, like the header used directly; it had been medium.
- **Test anchors** (re-run after any rule change):

  | Test | Expected |
  |---|---|
  | planted-bug folder | 29 findings (19 high, 5 medium, 5 low), 1 marked seccheck:ok |
  | `clickbooks_bak` | exactly 4 high |
  | `clickbooks` | 0 high/medium |
  | `localhost_bak` | auth findings for adb, fmq and blog ×2 |
  | `localhost` | 0 findings |
| `byuwards_bak` | 41 high/medium; portal body 570 `_filters` is high and portal 9523 `$val` is medium |
| `byuwards` | 0 high/medium |
| `byustakes_bak` | portal filter lines 3565-3574 (eq..lte) all high |
| `byustakes` | 0 high/medium (4 low `$field` lines plus 18 marked seccheck:ok) |
| `tallyho_bak` | 5 low (all Host header) |
| `tallyho` | 0 findings (1 marked seccheck:ok) |

## Changing the engine
`security_functions.php` is the only engine; there is no separate Python copy. After changing a rule, re-run the CLI on a known site and on a planted-bug folder, and compare the before and after JSON (`--format=json`) to see exactly which findings moved.
