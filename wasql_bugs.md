# WaSQL core bugs — moved to bugs.wasql.us

The list lives at **https://bugs.wasql.us**. From this repo use `python wbugs.py` (`--help` lists the
commands). It needs an admin's API key in `LOCAL/bugs.apikey`. Do **not** add bugs to this file.

All 111 bugs were copied from `wasql_bugs.db` on 2026-12-23 with their numbers unchanged.

## Still true, and worth keeping in front of you before fixing anything

- These are **core files shared by hundreds of sites** (`php/common.php`,
  `php/database.php`, `php/cron.php`, `wfiles/js/extras/wacss.js`). A fix is a framework
  change, not a site change — keep each one as small as possible.
- **JS fixes require re-minifying `wacss.min.js`** through the normal build step, or
  nothing changes for any site (pages load the minified bundle).
- Page `css`/`js` changes on a live site also need `?_menu=clearmin` to bust the `w_min`
  bundle.
- Re-grep line numbers before editing — the working copy moves on.

Severity: the old letters became A = high, B = medium, C and D = low.
