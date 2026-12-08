/**
 * server.groovy — Persistent WaSQL Groovy daemon
 *
 * Start:  groovy -cp "groovy/lib/*" groovy/server.groovy
 *
 * Endpoints
 *   GET  /ping               — health check
 *   GET  /status             — versions, config, thread pool, memory, in-flight requests (+stacks)
 *   GET  /stats[?reset=1]    — request statistics: totals, per endpoint/db, slowest, recent errors
 *   GET  /errors?endpoint=&db=&user= — error log (last 200 failures), filtered, newest first
 *   GET  /cancel?thread=     — cancel an in-flight request (aborts its JDBC connection, interrupts it)
 *   (these feed the WaSQL admin page Database > Groovy Manager and do not reset the idle timer)
 *   POST /query/{dbname}     — body = raw SQL        → queryResults → JSON
 *                              (header X-WaSQL-Stream: 1 → rows streamed as NDJSON while read, see RowStream)
 *   POST /execute/{dbname}   — body = raw SQL        → executeSQL   → JSON
 *   POST /executeps/{dbname} — body = JSON { "query":"...", "args":{} }
 *   POST /eval               — body = raw Groovy script
 *   GET  /reload             — flush module cache (recompile on next request)
 *   GET  /exit  | /shutdown  — graceful shutdown
 *
 * All responses: { "success": true,  "data": ... }
 *                { "success": false, "error": "..." }
 *
 * PID file: groovy/server.pid — written on start, deleted on stop.
 */

import com.sun.net.httpserver.HttpServer
import com.sun.net.httpserver.HttpExchange
import groovy.json.JsonGenerator
import groovy.json.JsonOutput
import groovy.json.JsonSlurper
import groovy.sql.Sql
import groovy.transform.Field
import java.lang.management.ManagementFactory
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicLong

// ── Shared state (@Field = Script instance field, visible from methods + threads) ──

@Field int    PORT            = (System.getenv('WASQL_GROOVY_PORT')    ?: '7070').toInteger()
// Handler threads. Generous on purpose: a request waiting for a database connection slot (see withDbSlot) holds a
// thread, so the pool must be big enough that those waits never delay quick queries, other databases or /status.
// Idle threads exit after 60s, so a large number costs nothing while the server is quiet.
@Field int    THREADS         = (System.getenv('WASQL_GROOVY_THREADS') ?: '128').toInteger()
// /eval (arbitrary Groovy for any token holder). WASQL_GROOVY_EVAL=0 (or false/no/off) disables it; default on.
@Field boolean EVAL_ENABLED   = !((System.getenv('WASQL_GROOVY_EVAL') ?: '1').trim().toLowerCase() in ['0', 'false', 'no', 'off'])
// Extra one-off threads allowed once all THREADS are busy and the 512-slot queue is full. Past this, requests get 503.
@Field int    OVERFLOW_MAX    = (System.getenv('WASQL_GROOVY_OVERFLOW_MAX') ?: '32').toInteger()
@Field int    MAX_BODY_MB     =(System.getenv('WASQL_GROOVY_MAX_BODY_MB') ?: '16').toInteger()
@Field long   IDLE_TIMEOUT_MS = { def m = System.getenv('WASQL_GROOVY_IDLE_MINUTES'); m ? m.toLong() * 60_000L : 60L * 60_000L }()
@Field String SCRIPT_DIR      = new File(getClass().protectionDomain.codeSource.location.path).parent
@Field File   PID_FILE        = new File(System.getenv('WASQL_GROOVY_PID_FILE')   ?: (SCRIPT_DIR + '/server.pid'))
@Field File   TOKEN_FILE      = new File(System.getenv('WASQL_GROOVY_TOKEN_FILE') ?: (SCRIPT_DIR + '/server.token'))
@Field String TOKEN           = System.getenv('WASQL_GROOVY_TOKEN') ?: UUID.randomUUID().toString()
@Field String PID             = ManagementFactory.getRuntimeMXBean().getName().split('@')[0]
@Field long   startedAt       = System.currentTimeMillis()
@Field def    lastActivity    = new AtomicLong(System.currentTimeMillis())
@Field def    modules         = new java.util.concurrent.ConcurrentHashMap<String, Object>()
@Field volatile Map DATABASE   = [:]
@Field def    serverRef       = null
@Field def    schedulerRef    = null
@Field def    poolRef         = null
// Rolling log cap: only when the launcher tells us which file stdout/stderr point at.
// A manual start (no WASQL_GROOVY_LOG_FILE) never trims anything.
@Field File   LOG_FILE        = System.getenv('WASQL_GROOVY_LOG_FILE') ? new File(System.getenv('WASQL_GROOVY_LOG_FILE')) : null
@Field long   LOG_MAX_BYTES   = (System.getenv('WASQL_GROOVY_LOG_MAX_MB') ?: '10').toLong() * 1024L * 1024L
@Field final Object LOG_LOCK  = new Object()
// Stuck-request watchdog: a request running longer than this is logged with its thread's stack.
@Field long   STUCK_MS        = (System.getenv('WASQL_GROOVY_STUCK_MINUTES') ?: '5').toLong() * 60_000L
// Auto-cancel: a request still running this many seconds AFTER its caller's own timeout (X-WaSQL-Timeout) is cancelled
// by the watchdog, since nobody can receive the result. Needed for c-tree, whose driver ignores setQueryTimeout and
// keeps a FairCom licence slot busy for nobody. 0 = disabled (report only).
@Field long   AUTOCANCEL_GRACE_MS = (System.getenv('WASQL_GROOVY_AUTOCANCEL_GRACE_SECONDS') ?: '60').toLong() * 1000L
// In-flight requests, keyed by the handler thread: [path, started, detail, reported]
@Field def    INFLIGHT        = new java.util.concurrent.ConcurrentHashMap<Thread, Map>()
// Database connection caps (see withDbSlot). Per <database> tag: max_connections="N" (0 = no cap) and
// max_user_connections="N" (one caller's share). Defaults: c-tree is capped, because FairCom licenses concurrent
// sessions and running out fails EVERYONE's queries; other database types are not capped unless configured.
@Field int    DEFAULT_CTREE_MAX_CONN = (System.getenv('WASQL_GROOVY_CTREE_MAX_CONNECTIONS') ?: '16').toInteger()
// how long a caller that sent no X-WaSQL-Timeout may wait for a connection slot before getting a "busy" error
@Field long   SLOT_WAIT_DEFAULT_MS   = 300_000L
@Field def    DB_SLOTS        = new java.util.concurrent.ConcurrentHashMap<String, java.util.concurrent.Semaphore>()
@Field def    USER_SLOTS      = new java.util.concurrent.ConcurrentHashMap<String, java.util.concurrent.Semaphore>()

@Field def DT_FMT   = java.time.format.DateTimeFormatter.ofPattern('yyyy-MM-dd HH:mm:ss')
@Field def DATE_FMT = java.time.format.DateTimeFormatter.ofPattern('yyyy-MM-dd')
@Field def TIME_FMT = java.time.format.DateTimeFormatter.ofPattern('HH:mm:ss')

//---------- begin function JSON
/**
* @describe immediately-invoked builder for the shared JsonGenerator - registers converters for SQL/java.time temporal types, CLOB/BLOB, arrays and PostgreSQL JSON so result sets serialize to readable JSON
* @return object
*	the configured, reusable JsonGenerator (assigned to JSON)
* @usage
*	respond(ex, 200, JSON.toJson(result))
*/
@Field def JSON = {
    def opts = new JsonGenerator.Options()
        .disableUnicodeEscaping()
        // ── SQL legacy types ──────────────────────────────────────────────────
        .addConverter(java.sql.Timestamp)          { v -> v.toLocalDateTime().format(DT_FMT) }
        .addConverter(java.sql.Date)               { v -> v.toLocalDate().format(DATE_FMT) }
        .addConverter(java.sql.Time)               { v -> v.toLocalTime().format(TIME_FMT) }
        .addConverter(java.util.Date)              { v -> v.toInstant().atZone(java.time.ZoneId.systemDefault()).toLocalDateTime().format(DT_FMT) }
        // ── java.time types (specific before Temporal catch-all) ─────────────
        .addConverter(java.time.LocalDateTime)     { v -> v.format(DT_FMT) }
        .addConverter(java.time.LocalDate)         { v -> v.format(DATE_FMT) }
        .addConverter(java.time.LocalTime)         { v -> v.format(TIME_FMT) }
        .addConverter(java.time.OffsetDateTime)    { v -> v.toLocalDateTime().format(DT_FMT) }
        .addConverter(java.time.ZonedDateTime)     { v -> v.toLocalDateTime().format(DT_FMT) }
        .addConverter(java.time.temporal.Temporal) { v -> v.toString() }
        // ── Binary / LOB ─────────────────────────────────────────────────────
        .addConverter(java.sql.Clob)               { v -> v.getSubString(1L, (int) v.length()) }
        .addConverter(java.sql.Blob)               { v -> v.getBytes(1L, (int) v.length()).encodeBase64().toString() }
        // ── PostgreSQL / other arrays ─────────────────────────────────────────
        .addConverter(java.sql.Array)              { v -> v.getArray().toList() }
    // ── PostgreSQL JSON/JSONB (PGobject) — only if pg driver is on classpath ─
    try {
        opts.addConverter(Class.forName('org.postgresql.util.PGobject')) { v ->
            def val = v.getValue()
            if (val == null) return null
            (v.type in ['json', 'jsonb']) ? new JsonSlurper().parseText(val) : val
        }
    } catch (ClassNotFoundException ignored) {}
    opts.build()
}()

@Field Map DRIVER_MAP = [
    hana      : 'hanadb',
    mssql     : 'mssqldb',
    mysql     : 'mysqldb',
    oracle    : 'oracledb',
    snowflake : 'snowflakedb',
    sqlite    : 'sqlitedb',
    ctree     : 'ctreedb',
    postgre   : 'postgresdb',
    msaccess  : 'msaccessdb',
    mscsv     : 'mscsvdb',
    msexcel   : 'msexceldb',
    firebird  : 'firebirddb',
    duckdb    : 'duckdb',
]

// JDBC driver class for each module — used to detect missing lib jars at startup.
@Field Map DRIVER_CLASS_MAP = [
    ctreedb    : 'ctree.jdbc.ctreeDriver',
    duckdb     : 'org.duckdb.DuckDBDriver',
    hanadb     : 'com.sap.db.jdbc.Driver',
    msaccessdb : 'net.ucanaccess.jdbc.UcanaccessDriver',
    mssqldb    : 'com.microsoft.sqlserver.jdbc.SQLServerDriver',
    mysqldb    : 'com.mysql.cj.jdbc.Driver',
    oracledb   : 'oracle.jdbc.OracleDriver',
    postgresdb : 'org.postgresql.Driver',
    snowflakedb: 'net.snowflake.client.jdbc.SnowflakeDriver',
    firebirddb : 'org.firebirdsql.jdbc.FBDriver',
    mscsvdb    : 'org.relique.jdbc.csv.CsvDriver',
    sqlitedb   : 'org.sqlite.JDBC',
]

// ── Methods ───────────────────────────────────────────────────────────────────

//---------- begin function log
/**
* @describe writes a timestamped line to stderr
* @param params msg string
* @return void
* @usage
*	log("Listening on port ${PORT}")
*/
void log(String msg) {
    // LOG_LOCK: trimLogIfNeeded holds it while rewriting the file, so no line lands mid-trim
    synchronized (LOG_LOCK) {
        System.err.println("[wasql-groovy] ${new Date().format('HH:mm:ss')} $msg")
    }
}

//---------- begin function readBody
/**
* @describe reads the request body as a trimmed UTF-8 string, enforcing the MAX_BODY_MB size limit (throws IllegalArgumentException if exceeded)
* @param params ex HttpExchange
* @return string
* @usage
*	query = readBody(ex)
*/
String readBody(HttpExchange ex) {
    long max = MAX_BODY_MB * 1024L * 1024L
    def len = ex.requestHeaders.getFirst('Content-Length')
    if (len && len.toLong() > max)
        throw new IllegalArgumentException("Request body exceeds ${MAX_BODY_MB} MB limit")
    // Read at most max+1 bytes so we can still detect an over-limit body when no
    // Content-Length is sent. InputStream.readNBytes(int) is Java 9+, so do it by
    // hand to keep the server compatible with Java 8.
    def bytes = readUpTo(ex.requestBody, (int) Math.min(max + 1, Integer.MAX_VALUE))
    if (bytes.length > max)
        throw new IllegalArgumentException("Request body exceeds ${MAX_BODY_MB} MB limit")
    return new String(bytes, 'UTF-8').trim()
}

//---------- begin function readUpTo
/**
* @describe reads up to cap bytes from a stream (Java 8 safe - no readNBytes/readAllBytes)
* @param params is InputStream, cap integer
* @return mixed
*	byte array of the bytes read (may be shorter than cap if the stream ends first)
* @usage
*	bytes = readUpTo(ex.requestBody, 1024)
*/
byte[] readUpTo(InputStream is, int cap) {
    def buf = new ByteArrayOutputStream()
    byte[] chunk = new byte[8192]
    int total = 0
    while (total < cap) {
        int want = Math.min(chunk.length, cap - total)
        int n = is.read(chunk, 0, want)
        if (n == -1) break
        buf.write(chunk, 0, n)
        total += n
    }
    return buf.toByteArray()
}

//---------- begin function loadModule
/**
* @describe compiles and evaluates a .groovy module from SCRIPT_DIR, caching the result so each module compiles only once (until /reload clears the cache)
* @param params name string
*	name: module name without the .groovy extension (e.g. 'mysqldb')
* @return object
* @usage
*	driver = loadModule('mysqldb')
*/
Object loadModule(String name) {
    def f = new File(SCRIPT_DIR, "${name}.groovy")
    if (!f.exists()) throw new RuntimeException("${name}.groovy not found in ${SCRIPT_DIR}")
    def parentCL = getClass().classLoader
    modules.computeIfAbsent(name) { n ->
        log("Compiling ${n}.groovy")
        def savedCL = Thread.currentThread().contextClassLoader
        try {
            // wasqlTrackConnection: a driver module's connect() hands its JDBC connection to the server
            // so /cancel can abort it. Only present inside the server - a module run from the CLI skips it.
            // wasqlCancelled: row loops ask it between rows and stop once /cancel has flagged their request -
            // the dependable cancel, since some drivers (c-tree) accept Connection.abort() but keep fetching
            def moduleBinding = new Binding()
            moduleBinding.setVariable('wasqlTrackConnection', { conn -> trackConnection(conn) })
            moduleBinding.setVariable('wasqlCancelled', { -> isCancelled() })
            // wasqlOpenSql: every driver's connect() opens its connection through this - a pooled one when the <database> tag
            // says pool="1", otherwise a plain new connection exactly as before (see openSql)
            moduleBinding.setVariable('wasqlOpenSql', { url, props, driverClass, params -> openSql(url as String, props as Properties, driverClass as String, params as Map) })
            new GroovyShell(parentCL, moduleBinding).evaluate(new File(SCRIPT_DIR, "${n}.groovy"))
        } finally {
            Thread.currentThread().contextClassLoader = savedCL
        }
    }
}

//---------- begin function queryFileDirs
/**
* @describe the folders /queryfile may write into: this install's php/temp and php/temp2, plus any listed in
*	WASQL_GROOVY_FILE_DIRS (separated by the OS path separator - ':' on Linux, ';' on Windows). Canonical paths, so a
*	symlinked temp folder (e.g. php/temp -> /webdata/tempdata) matches either way and '..' cannot climb out
* @return list
*	canonical folder paths
*/
List queryFileDirs() {
    def root = new File(SCRIPT_DIR).absoluteFile.parentFile     // groovy/.. = the WaSQL install
    def dirs = [new File(root, 'php/temp'), new File(root, 'php/temp2')]
    (System.getenv('WASQL_GROOVY_FILE_DIRS') ?: '').split(java.util.regex.Pattern.quote(File.pathSeparator)).each { d ->
        if (d.trim()) dirs << new File(d.trim())
    }
    return dirs.collect { it.canonicalPath }
}

//---------- begin function checkQueryFilePath
/**
* @describe validates a /queryfile filename: it must sit inside one of queryFileDirs() and must not have a script
*	extension. php/temp is served by the web server, so without this a query whose output looks like PHP could be
*	written as x.php there and then requested over HTTP - and any other path the JVM can write was fair game too
* @param params filename string
* @return string
*	the canonical path to write
* @usage
*	req.filename = checkQueryFilePath(req.filename as String)
*/
String checkQueryFilePath(String filename) {
    def f = new File(filename)
    if (!f.isAbsolute()) throw new SecurityException("filename must be an absolute path inside ${queryFileDirs().join(' or ')}")
    String target = f.canonicalPath
    def dirs = queryFileDirs()
    if (!dirs.any { d -> target.startsWith(d + File.separator) }) {
        throw new SecurityException("filename '${filename}' is outside the folders /queryfile may write to (${dirs.join(', ')}). Write under php/temp, or add the folder to WASQL_GROOVY_FILE_DIRS.".toString())
    }
    String name = f.name.toLowerCase()
    def blocked = ['.php', '.phtml', '.phar', '.php3', '.php4', '.php5', '.php7', '.php8', '.pht', '.shtml',
                   '.htaccess', '.htpasswd', '.cgi', '.pl', '.py', '.sh', '.jsp', '.asp', '.aspx', '.exe', '.bat', '.cmd']
    if (name.startsWith('.ht') || blocked.any { name.endsWith(it) || name.contains(it + '.') }) {
        throw new SecurityException("filename '${f.name}' has a script extension - /queryfile only writes data files such as .csv".toString())
    }
    return target
}

//---------- begin function caseInsensitiveDbMap
/**
* @describe copies config.xml's databases into a map keyed case-insensitively. PHP lowercases database names
*	(config.php) but config.xml may say name="CTree_Prod"; an exact-case lookup answered "not found", which made PHP
*	call /reload - retiring every pool - on every single query
* @param params m Map - database name -> settings, as parsed from config.xml
* @return map
*	TreeMap with String.CASE_INSENSITIVE_ORDER
* @usage
*	DATABASE = caseInsensitiveDbMap(cfg.DATABASE as Map)
*/
Map caseInsensitiveDbMap(Map m) {
    def out = new TreeMap<String, Object>(String.CASE_INSENSITIVE_ORDER)
    (m ?: [:]).each { k, v -> if (k != null) out.put(k.toString(), v) }
    return out
}

//---------- begin function canonicalDbName
/**
* @describe the database name exactly as config.xml spells it (DATABASE is case-insensitive), or the name as given if unknown
* @param params dbname string
* @return string
* @usage
*	dbname = canonicalDbName(dbname)
*/
String canonicalDbName(String dbname) {
    if (dbname == null) return null
    def k = DATABASE.keySet().find { it.toString().equalsIgnoreCase(dbname) }
    return k != null ? k.toString() : dbname
}

//---------- begin function resolveDriver
/**
* @describe resolves a configured database name to its driver module and connection params (throws IllegalArgumentException if unknown or unsupported dbtype)
* @param params dbname string
*	dbname: database name from a database tag in config.xml
* @return map
*	[driver: module object, params: connection param map]
* @usage
*	drv = resolveDriver('mydb'); drv.driver.queryResults(sql, drv.params)
*/
Map resolveDriver(String dbname) {
    def dbconf = DATABASE[dbname]
    if (!dbconf) throw new IllegalArgumentException("Database '${dbname}' not found in config.xml. Available: ${DATABASE.keySet().sort().join(', ')}")
    def dbtype  = (dbconf.dbtype ?: '').toLowerCase()
    def modName = DRIVER_MAP.find { k, _ -> dbtype.startsWith(k) }?.value
    if (!modName) throw new IllegalArgumentException("Unsupported database type: '${dbtype}'")
    return [driver: loadModule(modName), params: [:] + dbconf]
}

//---------- begin function pathParam
/**
* @describe extracts the URL-decoded path segment after a known prefix, e.g. pathParam(ex, '/query/') on '/query/my_db' returns 'my_db'
* @param params ex HttpExchange, prefix string
* @return string
* @usage
*	dbname = pathParam(ex, '/query/')
*/
String pathParam(HttpExchange ex, String prefix) {
    URLDecoder.decode(ex.requestURI.path.substring(prefix.length()), 'UTF-8').trim()
}

//---------- begin function queryParams
/**
* @describe parses the request's query string into a URL-decoded map (values default to '' when absent)
* @param params ex HttpExchange
* @return map
* @usage
*	q = queryParams(ex); op = q.op
*/
Map queryParams(HttpExchange ex) {
    def out = [:]
    def raw = ex.requestURI.rawQuery
    if (raw) raw.split('&').each { pair ->
        def kv = pair.split('=', 2)
        if (kv.length && kv[0]) out[URLDecoder.decode(kv[0], 'UTF-8')] = kv.length > 1 ? URLDecoder.decode(kv[1], 'UTF-8') : ''
    }
    return out
}

// ── JDBC DatabaseMetaData helpers (ODBC-free schema introspection) ─────────────
// A blank/absent schema means "all schemas" (null pattern).

//---------- begin function metaTables
/**
* @describe lists table names via JDBC DatabaseMetaData (blank/null schema = all schemas)
* @param params md object, schema string
*	md: DatabaseMetaData from the JDBC connection
* @return list
*	table names, sorted
* @usage
*	tables = metaTables(md, 'dbo')
*/
List metaTables(md, String schema) {
    def rs = md.getTables(null, (schema ?: null), '%', ['TABLE'] as String[])
    def out = []
    try { while (rs.next()) out << rs.getString('TABLE_NAME') } finally { rs.close() }
    out.sort()
}

//---------- begin function metaColumns
/**
* @describe introspects a table's columns via the ResultSetMetaData of "SELECT * FROM t WHERE 1=0" - far faster than DatabaseMetaData.getColumns() on some drivers and works for every JDBC driver, but column DEFAULT values are not available
* @param params conn object, md object, schema string, table string
*	conn: the JDBC connection
*	md: DatabaseMetaData from the connection (used to resolve the schema)
*	schema: schema name, or blank/null to auto-resolve
*	table: table name (required)
* @return list
*	list of maps [name, type, size, scale, nullable, default, position]
* @usage
*	cols = metaColumns(sql.connection, md, null, 'users')
*/
List metaColumns(conn, md, String schema, String table) {
    if (!table) throw new IllegalArgumentException("meta columns: 'table' is required")
    // resolve the schema (needed to qualify the table) when the caller didn't supply one
    def eff = schema
    if (!eff) {
        def rt = md.getTables(null, null, table, ['TABLE'] as String[])
        try { if (rt.next()) eff = rt.getString('TABLE_SCHEM') } finally { rt.close() }
    }
    // guard: only simple identifiers may be interpolated into the introspection SQL
    def ok = { s -> s == null || s ==~ /[A-Za-z0-9_$#]+/ }
    if (!ok(eff) || !ok(table)) throw new IllegalArgumentException("invalid table/schema name")
    def ref = eff ? "${eff}.${table}" : table
    def st = conn.createStatement()
    def out = []
    try {
        def rs = st.executeQuery("SELECT * FROM ${ref} WHERE 1=0")
        try {
            def m  = rs.getMetaData()
            int cc = m.getColumnCount()
            for (int i = 1; i <= cc; i++) {
                out << [
                    name    : m.getColumnName(i),
                    type    : m.getColumnTypeName(i),
                    size    : m.getPrecision(i),
                    scale   : m.getScale(i),
                    nullable: (m.isNullable(i) == java.sql.ResultSetMetaData.columnNoNulls) ? 0 : 1,
                    'default': null,
                    position: i
                ]
            }
        } finally { rs.close() }
    } finally { st.close() }
    out
}

//---------- begin function metaPrimaryKey
/**
* @describe returns a table's primary-key name and columns via JDBC DatabaseMetaData
* @param params md object, schema string, table string
*	md: DatabaseMetaData from the JDBC connection
*	schema: schema to filter by, or blank/null for all schemas
* @return map
*	[name: pk name or null, cols: ordered set of column names]
* @usage
*	pk = metaPrimaryKey(md, null, 'users')
*/
Map metaPrimaryKey(md, String schema, String table) {
    def rs = md.getPrimaryKeys(null, (schema ?: null), table)
    def name = null
    def cols = [] as LinkedHashSet
    try { while (rs.next()) { name = rs.getString('PK_NAME'); cols << rs.getString('COLUMN_NAME') } } finally { rs.close() }
    [name: name, cols: cols]
}

//---------- begin function metaIndexes
/**
* @describe lists a table's indexes via JDBC DatabaseMetaData, flagging primary and unique keys (throws IllegalArgumentException if table is missing)
* @param params md object, schema string, table string
*	md: DatabaseMetaData from the JDBC connection
*	schema: schema to filter by, or blank/null for all schemas
*	table: table name (required)
* @return list
*	list of maps [key_name, column_name, seq_in_index, is_unique, is_primary, index_type]
* @usage
*	idx = metaIndexes(md, null, 'users')
*/
List metaIndexes(md, String schema, String table) {
    if (!table) throw new IllegalArgumentException("meta indexes: 'table' is required")
    def pk = metaPrimaryKey(md, schema, table)
    def rs = md.getIndexInfo(null, (schema ?: null), table, false, false)
    def out = []
    try {
        while (rs.next()) {
            def iname = rs.getString('INDEX_NAME')
            if (iname == null) continue   // tableIndexStatistic row has a null index name
            out << [
                key_name    : iname,
                column_name : rs.getString('COLUMN_NAME'),
                seq_in_index: rs.getInt('ORDINAL_POSITION'),
                is_unique   : rs.getBoolean('NON_UNIQUE') ? 0 : 1,
                is_primary  : (iname == pk.name) ? 1 : 0,
                index_type  : rs.getInt('TYPE')
            ]
        }
    } finally { rs.close() }
    out
}

//---------- begin function metaDDL
/**
* @describe builds a best-effort CREATE TABLE statement from column and primary-key metadata (column DEFAULTs are unavailable - see metaColumns)
* @param params conn object, md object, schema string, table string
*	conn: the JDBC connection
*	md: DatabaseMetaData from the connection
*	schema: schema name, or blank/null
* @return string
*	the CREATE TABLE DDL, or a "-- table not found" comment
* @usage
*	ddl = metaDDL(sql.connection, md, null, 'users')
*/
String metaDDL(conn, md, String schema, String table) {
    def cols = metaColumns(conn, md, schema, table)
    if (!cols) return "-- table not found: ${schema ? schema + '.' : ''}${table}"
    def pk = metaPrimaryKey(md, schema, table)
    def lines = cols.collect { col ->
        def t = col.type
        def lt = (col.type ?: '').toLowerCase()
        if (col.scale && col.scale > 0)      t = "${col.type}(${col.size},${col.scale})"
        else if (col.size && col.size > 0 && (lt.contains('char') || lt in ['numeric', 'decimal'])) t = "${col.type}(${col.size})"
        def line = "\t${col.name} ${t}"
        if (col.nullable == 0) line += ' NOT NULL'
        if (col.'default' != null && col.'default'.toString().trim()) line += " DEFAULT ${col.'default'}"
        line
    }
    if (pk.cols) lines << "\tPRIMARY KEY (${pk.cols.join(', ')})"
    def name = schema ? "${schema}.${table}" : table
    "CREATE TABLE ${name} (\n" + lines.join(',\n') + "\n)"
}

//---------- begin function respond
/**
* @describe sends a JSON response with the given HTTP status code
* @param params ex HttpExchange, code integer, json string
* @return void
* @usage
*	respond(ex, 200, wrapOk(result))
*/
void respond(HttpExchange ex, int code, String json) {
    respondAs(ex, code, 'application/json; charset=UTF-8', json)
}

//---------- begin function respondAs
/**
* @describe sends a response with an explicit content type and HTTP status code
* @param params ex HttpExchange, code integer, contentType string, body string
* @return void
* @usage
*	respondAs(ex, 200, 'text/html; charset=UTF-8', html)
*/
void respondAs(HttpExchange ex, int code, String contentType, String body) {
    // a leftover interrupt flag (from /cancel) would make the NIO socket write below close the connection
    // with ClosedByInterruptException - the caller would get an empty reply instead of this response
    Thread.interrupted()
    // note the outcome on the in-flight entry for /stats (error text for failures)
    def entry = INFLIGHT[Thread.currentThread()]
    // the caller already hung up (a handler's catch block answering the disconnect below) - nothing can be
    // delivered, and the 499 + reason recorded when the disconnect was detected must not be overwritten
    if (entry != null && entry.clientGone) return
    if (entry != null) {
        entry.code = code
        if (code >= 400) {
            def msg = body
            try { def j = new JsonSlurper().parseText(body); if (j instanceof Map && j.error) msg = j.error.toString() } catch (Exception ignored) {}
            if (entry.cancelled) {
                // the driver error from an aborted connection is cryptic - say what really happened
                msg  = "${entry.cancelReason ?: 'Cancelled from Groovy Manager'} (${msg})".toString()
                body = wrapErr(msg)
            }
            entry.error = msg.replaceAll(/\s+/, ' ').trim().take(300)
        }
    }
    byte[] b = body.getBytes('UTF-8')
    try {
        ex.responseHeaders.set('Content-Type', contentType)
        ex.sendResponseHeaders(code, b.length)
        def os = ex.responseBody
        os.write(b)
        os.close()
    } catch (IOException ioe) {
        // The caller closed the connection before the reply went out - almost always PHP's curl timeout
        // (dbGroovyQueryResults -timeout) firing while the query was still running. Do NOT close the
        // fixed-length stream in a finally: its close() throws "insufficient bytes written to stream",
        // which used to replace this real cause in the log.
        throw clientGone(ex, ioe, 'before the response was sent')
    }
}

//---------- begin function clientGone
/**
* @describe records that the caller hung up (code 499 + reason on the in-flight entry, so respondAs sends nothing more and
*	/stats counts it as a failure), closes the exchange, and returns an IOException whose message says what happened
* @param params ex HttpExchange, ioe IOException, when string
*	when: e.g. 'before the response was sent', 'after 1200 of the rows were sent'
* @return object
*	IOException to throw
* @usage
*	throw clientGone(ex, ioe, 'before the response was sent')
*/
IOException clientGone(HttpExchange ex, IOException ioe, String when) {
    def entry = INFLIGHT[Thread.currentThread()]
    long ranS = entry != null ? (System.currentTimeMillis() - (entry.started as long)).intdiv(1000) : -1L
    int callerTimeout = entry != null ? ((entry.timeout ?: 0) as int) : 0
    def msg = "client disconnected ${when} - request ran ${ranS}s"
    msg += callerTimeout > 0 ? ", caller timeout was ${callerTimeout}s" : ''
    msg += " (${ioe.class.simpleName}: ${ioe.message})"
    if (entry != null) {
        entry.clientGone = true
        entry.code  = 499      // nginx's "client closed request" - counted as a failure in /stats
        entry.error = msg.toString().take(300)
    }
    try { ex.close() } catch (Exception ignored) {}
    return new IOException(msg.toString(), ioe)
}

//---------- begin class RowStream
/**
* @describe streams a query's rows to the caller as they are read, so the server never holds a result set in memory.
*	Wire format (Content-Type application/x-ndjson, chunked): one JSON object per line per row, then exactly one
*	control line, which is a JSON ARRAY so it can never be mistaken for a row:
*	  ["end", rowCount]      the result is complete
*	  ["error", "message"]   the query failed after rows were already sent - the caller must discard them
*	A stream with no control line was cut off and is incomplete. Headers are only sent with the first row (or at
*	finish), so an error before any row still gets a normal JSON error response with a 4xx/5xx status.
*	Drivers use it through params.rowsink: their row loop's `recs << rec` lands in leftShift.
* @usage
*	def stream = new RowStream(ex, JSON, { IOException ioe, String when -> clientGone(ex, ioe, when) })
*	drv.driver.queryResults(query, params + [format: 'list', rowsink: stream]); stream.finish()
*/
class RowStream {
    final HttpExchange ex
    final def json                // the server's JsonGenerator - same date/LOB/array conversion as a normal response
    final Closure onGone          // (IOException, String when) -> IOException, see clientGone
    OutputStream out = null
    long count = 0
    static final byte[] NL = [10] as byte[]

    RowStream(HttpExchange ex, def json, Closure onGone) {
        this.ex = ex
        this.json = json
        this.onGone = onGone
    }
    /** true once headers (and possibly rows) have gone out - after that, errors must go in-stream */
    boolean isStarted() { out != null }
    int size() { count as int }

    private void start() {
        ex.responseHeaders.set('Content-Type', 'application/x-ndjson; charset=UTF-8')
        ex.sendResponseHeaders(200, 0)                       // 0 = chunked: length unknown until the last row
        out = new BufferedOutputStream(ex.responseBody, 65536)
    }
    private void writeLine(Object value) {
        try {
            if (out == null) start()
            out.write(json.toJson(value).getBytes('UTF-8'))
            out.write(NL)
        } catch (IOException ioe) {
            // the caller hung up: stop the query now, instead of reading the rest of the result for nobody
            throw onGone.call(ioe, count > 0 ? "after ${count} rows were sent".toString() : 'before the response was sent')
        }
    }
    /** a driver's `recs << rec` */
    RowStream leftShift(Object row) {
        writeLine(row)
        count++
        return this
    }
    /** completes the stream with ["end", rowCount] */
    void finish() {
        writeLine(['end', count])
        try { out.close() } catch (IOException ioe) { throw onGone.call(ioe, 'before the end of the result was sent') }
    }
    /** ends a started stream with ["error", message] - the caller discards any rows it already received */
    void fail(String message) {
        try {
            if (out == null) start()
            out.write(json.toJson(['error', message ?: 'unknown error']).getBytes('UTF-8'))
            out.write(NL)
            out.close()
        } catch (IOException ignored) {
            // the caller is gone as well - nothing more can be delivered
        }
    }
}

//---------- begin class CappedOutputStream
/**
* @describe in-memory output stream that keeps at most max bytes and silently drops the rest (truncated is set), used for /eval output
*/
class CappedOutputStream extends ByteArrayOutputStream {
    final int max
    boolean truncated = false
    CappedOutputStream(int max) { this.max = max }
    @Override synchronized void write(int b) {
        if (count >= max) { truncated = true; return }
        super.write(b)
    }
    @Override synchronized void write(byte[] b, int off, int len) {
        int room = max - count
        if (room <= 0) { truncated = true; return }
        if (len > room) { len = room; truncated = true }
        super.write(b, off, len)
    }
}
@Field int EVAL_OUTPUT_MAX_BYTES = (System.getenv('WASQL_GROOVY_EVAL_OUTPUT_MAX_MB') ?: '5').toInteger() * 1024 * 1024

//---------- begin function callerTimeout
/**
* @describe applies the caller's own timeout (X-WaSQL-Timeout header, seconds) as the statement's querytimeout, just under it,
*	so the database cancels a query the caller has stopped waiting for instead of running on for nobody. A querytimeout
*	attribute on the database tag in config.xml wins. No header (older PHP cores) = params unchanged, driver defaults apply.
* @param params params Map
*	params: the driver params from resolveDriver (a private copy - safe to change)
* @return map
*	the same params map
* @usage
*	def result = drv.driver.queryResults(query, callerTimeout(drv.params) + [format: 'list'])
*/
Map callerTimeout(Map params) {
    def entry = INFLIGHT[Thread.currentThread()]
    int t = entry != null ? ((entry.timeout ?: 0) as int) : 0
    if (t <= 0) return params
    def configured = params.querytimeout?.toString()?.trim()
    if (configured) return params
    // only the time the caller has LEFT counts - waiting for a connection slot (withDbSlot) used some of it - minus a
    // margin for connecting and sending the reply: 10% of the timeout, between 1 and 10 seconds
    int margin = Math.min(10, Math.max(1, t.intdiv(10)))
    int elapsed = ((System.currentTimeMillis() - (entry.started as long)).intdiv(1000)) as int
    params.querytimeout = Math.max(1, t - elapsed - margin)
    return params
}

//---------- begin function wrapOk
/**
* @describe wraps a successful result in the { "success": true, "data": ... } envelope (raw JSON strings are embedded as-is, everything else is serialized)
* @param params result mixed
*	result: the driver result (JSON string, list, map, number, etc.)
* @return string
* @usage
*	respond(ex, 200, wrapOk(rows))
*/
String wrapOk(Object result) {
    if (result instanceof String) {
        def t = result.trim()
        if (t.startsWith('[') || t.startsWith('{')) {
            return "{\"success\":true,\"data\":${t}}"
        }
    }
    return JSON.toJson([success: true, data: result])
}

//---------- begin function wrapErr
/**
* @describe wraps an error message in the { "success": false, "error": ... } envelope
* @param params msg string
* @return string
* @usage
*	respond(ex, 500, wrapErr(e.message))
*/
String wrapErr(String msg) {
    return JsonOutput.toJson([success: false, error: msg])
}

//---------- begin function errorCode
/**
* @describe maps an exception to an HTTP status code - 400 for caller errors (bad SQL, missing params), 500 for server/driver errors
* @param params e Exception
* @return integer
* @usage
*	respond(ex, errorCode(e), wrapErr(e.message))
*/
int errorCode(Exception e) {
    if (e instanceof BusyException || e instanceof java.sql.SQLTransientConnectionException) return 503
    if (e instanceof SecurityException) return 403      // e.g. a /queryfile path outside the allowed folders
    (e instanceof IllegalArgumentException
  || e instanceof java.sql.SQLSyntaxErrorException
  || e instanceof UnsupportedOperationException) ? 400 : 500
}

//---------- begin class BusyException
/**
* @describe thrown when a request could not get a database connection slot in time (withDbSlot) - answered with HTTP 503
*/
class BusyException extends RuntimeException {
    BusyException(String msg) { super(msg) }
}

//---------- begin function dbSlotLimits
/**
* @describe connection caps for a database: [db: total concurrent connections (0 = no cap), user: one caller's share]
*	from the max_connections / max_user_connections attributes on its database tag. c-tree defaults to
*	DEFAULT_CTREE_MAX_CONN (env WASQL_GROOVY_CTREE_MAX_CONNECTIONS); other types are uncapped by default.
*	A caller's share defaults to a quarter of the cap (at least 1).
* @param params dbconf Map
* @return map
* @usage
*	def caps = dbSlotLimits(DATABASE['mydb'])
*/
Map dbSlotLimits(Map dbconf) {
    def raw = dbconf?.max_connections?.toString()?.trim()
    boolean isCtree = (dbconf?.dbtype ?: '').toString().toLowerCase().startsWith('ctree')
    int dbLimit = raw?.isInteger() ? Math.max(0, raw as int) : (isCtree ? DEFAULT_CTREE_MAX_CONN : 0)
    if (dbLimit <= 0) return [db: 0, user: 0]
    def rawUser = dbconf?.max_user_connections?.toString()?.trim()
    int userLimit = rawUser?.isInteger() ? (rawUser as int) : Math.max(1, dbLimit.intdiv(4))
    userLimit = Math.max(1, Math.min(userLimit, dbLimit))
    return [db: dbLimit, user: userLimit]
}

//---------- begin function withDbSlot
/**
* @describe runs body while holding one of the database's connection slots, so no more than max_connections requests
*	use that database at once (a FairCom c-tree licence counts concurrent sessions - running out fails everyone's
*	queries). A caller first waits for its own share (max_user_connections) and then for a free connection, both in
*	arrival order, so one person firing many queries cannot crowd out everyone else. If no slot frees up before the
*	caller's own timeout (X-WaSQL-Timeout, else SLOT_WAIT_DEFAULT_MS) it throws BusyException (HTTP 503) with a clear
*	message, instead of the caller timing out with no explanation. Uncapped databases run body straight away.
* @param params dbname string, body Closure
* @return mixed
*	whatever body returns
* @usage
*	def rows = withDbSlot(dbname) { drv.driver.queryResults(query, callerTimeout(drv.params)) }
*/
def withDbSlot(String dbname, Closure body) {
    dbname = canonicalDbName(dbname)    // one semaphore per database whatever casing the caller used, or caps could be bypassed
    def caps = dbSlotLimits(DATABASE[dbname] as Map)
    if (caps.db <= 0) return body.call()
    def entry = INFLIGHT[Thread.currentThread()]
    String caller = "${entry?.user ?: 'anonymous'}@${entry?.host ?: ''}".toString()
    // keyed by the limit too: when config.xml changes the cap (/reload), new requests get a fresh semaphore and
    // the old one simply drains as its holders finish
    def dbSem   = DB_SLOTS.computeIfAbsent("${dbname}|${caps.db}".toString()) { new java.util.concurrent.Semaphore(caps.db as int, true) }
    def userSem = USER_SLOTS.computeIfAbsent("${dbname}|${caller}|${caps.user}".toString()) { new java.util.concurrent.Semaphore(caps.user as int, true) }
    long now = System.currentTimeMillis()
    int callerWait = entry != null ? ((entry.timeout ?: 0) as int) : 0
    long started = entry != null ? (entry.started as long) : now
    // give up a little before the caller does, so the "busy" answer still reaches it
    long deadline = callerWait > 0 ? started + (callerWait - Math.min(10, Math.max(1, callerWait.intdiv(10)))) * 1000L
                                   : now + SLOT_WAIT_DEFAULT_MS
    long t0 = now
    if (entry != null) entry.phase = "waiting for your turn on ${dbname} (max ${caps.user} at once per caller)".toString()
    if (!userSem.tryAcquire(Math.max(0L, deadline - System.currentTimeMillis()), TimeUnit.MILLISECONDS)) {
        if (entry != null) entry.phase = ''
        throw new BusyException("Busy: you already have ${caps.user} queries running on '${dbname}' - waited ${(System.currentTimeMillis() - t0).intdiv(1000)}s for one of them to finish. Wait for those to complete, or raise max_user_connections on the <database> tag in config.xml.".toString())
    }
    try {
        if (entry != null) entry.phase = "waiting for a free connection to ${dbname} (${caps.db} max, ${dbSem.queueLength} waiting)".toString()
        if (!dbSem.tryAcquire(Math.max(0L, deadline - System.currentTimeMillis()), TimeUnit.MILLISECONDS)) {
            throw new BusyException("Busy: all ${caps.db} connections to '${dbname}' are in use (${dbSem.queueLength} more requests waiting) - waited ${(System.currentTimeMillis() - t0).intdiv(1000)}s. Try again shortly; max_connections on the <database> tag in config.xml sets the cap (keep it within the database licence).".toString())
        }
        try {
            long waited = System.currentTimeMillis() - t0
            if (entry != null) { entry.phase = ''; entry.slot_wait_ms = waited }
            if (waited >= 5000) log("Waited ${waited.intdiv(1000)}s for a ${dbname} connection slot (cap ${caps.db})${who()}")
            return body.call()
        } finally {
            dbSem.release()
        }
    } finally {
        if (entry != null) entry.phase = ''
        userSem.release()
    }
}

//---------- begin function slotStatus
/**
* @describe current connection-slot use per capped database, for /status: [db, max, in_use, waiting]
* @return list
* @usage
*	slotStatus()
*/
List slotStatus() {
    DB_SLOTS.collect { String key, sem ->
        def parts = key.split('\\|')
        int max = parts[1] as int
        [db: parts[0], max: max, in_use: max - sem.availablePermits(), waiting: sem.queueLength]
    }.findAll { s ->
        // a semaphore left over from an older cap (config.xml changed) only matters while it still has holders
        s.in_use > 0 || s.waiting > 0 || (DATABASE[s.db] != null && dbSlotLimits(DATABASE[s.db] as Map).db == s.max)
    }.sort { it.db }
}

// USER_SLOTS keys that were fully idle at the previous sweep (see pruneUserSlots)
@Field Set USER_SLOTS_IDLE = new HashSet<String>()

//---------- begin function pruneUserSlots
/**
* @describe called by the watchdog every minute - drops per-caller semaphores nobody holds or waits on, so USER_SLOTS does not
*	grow by one entry per distinct user@host forever. A semaphore is removed only after it was idle at two sweeps in a row
*	(about a minute apart), which keeps the window where a request holds a just-fetched semaphore it has not acquired yet
*	practically closed.
* @return void
* @usage
*	pruneUserSlots()
*/
void pruneUserSlots() {
    Set idleNow = new HashSet<String>()
    USER_SLOTS.each { String key, sem ->
        int limit = key.substring(key.lastIndexOf('|') + 1) as int
        boolean idle = sem.availablePermits() == limit && !sem.hasQueuedThreads()
        if (!idle) return
        if (USER_SLOTS_IDLE.contains(key)) USER_SLOTS.remove(key, sem) else idleNow << key
    }
    USER_SLOTS_IDLE = idleNow
}

//---------- begin function checkAuth
/**
* @describe checks the X-WaSQL-Token request header against the server token - on failure it has already written a 401 response
* @param params ex HttpExchange
* @return boolean
*	true if authorized, false if a 401 was sent
* @usage
*	if (!checkAuth(ex)) return
*/
boolean checkAuth(HttpExchange ex) {
    // constant-time comparison: String.equals stops at the first differing character, which leaks how much of the token matched
    def sent = ex.requestHeaders.getFirst('X-WaSQL-Token')
    if (sent != null && java.security.MessageDigest.isEqual(sent.getBytes('UTF-8'), TOKEN.getBytes('UTF-8'))) return true
    respond(ex, 401, wrapErr('Unauthorized'))
    return false
}

//---------- begin function deleteIfOwn
/**
* @describe deletes the pid or token file only while it still holds THIS server's value. A Restart can launch the next
*	server (which writes the same paths) while this JVM is still winding down - the port is already free, so PHP sees
*	it as stopped. Deleting by path alone then removed the NEW server's files, leaving it running but unreachable
*	("Port in use ... which WaSQL did not start" - bug #108).
* @param params f File, own String
*	f: PID_FILE or TOKEN_FILE
*	own: the value this server wrote into it (PID or TOKEN)
* @return boolean - true if the file was ours and is now deleted
* @usage
*	deleteIfOwn(PID_FILE, PID)
*/
boolean deleteIfOwn(File f, String own) {
    try {
        if (!f.isFile()) return false
        if (f.text.trim() != own) return false
        return f.delete()
    } catch (Throwable ignored) {
        return false
    }
}

//---------- begin function doShutdown
/**
* @describe gracefully shuts the daemon down - deletes its own pid/token files (never a newer server's), stops the HTTP server and scheduler, then exits the JVM
* @param params reason string
*	reason: reason for shutdown, written to the log
* @return void
* @usage
*	doShutdown('idle timeout')
*/
@Field final java.util.concurrent.atomic.AtomicBoolean SHUTTING_DOWN = new java.util.concurrent.atomic.AtomicBoolean(false)

void doShutdown(String reason) {
    // /shutdown and the idle watchdog can fire together - only the first one runs the shutdown
    if (!SHUTTING_DOWN.compareAndSet(false, true)) return
    log("Shutting down: ${reason}")
    deleteIfOwn(PID_FILE, PID)
    deleteIfOwn(TOKEN_FILE, TOKEN)
    serverRef?.stop(5)
    closeAllPools('shutdown')
    schedulerRef?.shutdown()
    schedulerRef?.awaitTermination(5, TimeUnit.SECONDS)
    System.exit(0)
}

//---------- begin function route
/**
* @describe registers an endpoint whose handler is tracked in INFLIGHT while it runs, so the watchdog can report requests that never finish
* @param params path string, handler Closure
*	path: context path, e.g. '/query/'
*	handler: closure taking the HttpExchange
* @return object
*	the HttpContext
* @usage
*	route('/ping') { HttpExchange ex -> respond(ex, 200, '{}') }
*/
def route(String path, Closure handler) {
    serverRef.createContext(path, { HttpExchange ex ->
        def t = Thread.currentThread()
        // past the overflow cap (see overflowPolicy): answer 503 at once instead of piling up another long-lived thread
        if (t.name.startsWith('wasql-shed-')) {
            try { respond(ex, 503, wrapErr("Busy: the Groovy server is saturated (${THREADS} threads busy, queue full, ${OVERFLOW_MAX} overflow threads in use). Try again shortly.".toString())) }
            catch (Exception ignored) { try { ex.close() } catch (Exception ignored2) {} }
            return
        }
        def entry = new java.util.concurrent.ConcurrentHashMap<String, Object>()
        entry.id       = REQUEST_SEQ.incrementAndGet()   // unique per request - thread names are reused, so cancels match on this
        entry.ctx      = path
        entry.path     = ex.requestURI.path
        entry.started  = System.currentTimeMillis()
        entry.detail   = ''
        entry.reported = false
        entry.code     = 0      // set by respondAs; still 0 if the handler died without responding
        entry.conns    = new java.util.concurrent.CopyOnWriteArrayList()   // JDBC connections opened by this request (trackConnection)
        entry.pooledDs = new java.util.concurrent.ConcurrentHashMap()      // connection -> its pool, for the ones borrowed from a pool (openSql)
        entry.cancelled = false
        // who is calling - sent by PHP's dbGroovyHttp (blank for callers that do not send them)
        entry.user     = cleanIdentity(ex.requestHeaders.getFirst('X-WaSQL-User'), 64)
        entry.host     = cleanIdentity(ex.requestHeaders.getFirst('X-WaSQL-Host'), 100)
        // how long the caller will wait, in seconds (PHP's -timeout, sent by dbGroovyQueryResults; 0 = not sent).
        // Drives the statement querytimeout (callerTimeout) and when the watchdog calls the request stuck.
        def callerWait = (ex.requestHeaders.getFirst('X-WaSQL-Timeout') ?: '').trim()
        entry.timeout  = callerWait.isInteger() ? Math.max(0, callerWait as int) : 0
        entry.clientGone = false
        INFLIGHT[t] = entry
        try { handler.call(ex) } finally {
            // a handler that died without answering would leave the connection open until the client gives up
            if (entry.code == 0) { try { ex.close() } catch (Exception ignored) {} }
            INFLIGHT.remove(t)
            // a long query counts as activity until it ENDS - otherwise a 50-minute query leaves only 10 minutes
            // of the 60-minute idle window, and the server could shut down right under the caller's next request
            if (path in WORK_ENDPOINTS) lastActivity.set(System.currentTimeMillis())
            try { recordStats(entry, System.currentTimeMillis() - (entry.started as long)) } catch (Exception ignored) {}
        }
    } as com.sun.net.httpserver.HttpHandler)
}

// ── Request statistics (/stats) ─────────────────────────────────────────────────
// Counted when each request finishes (route's finally). "Work" endpoints feed the totals,
// per-database counters, per-minute buckets, slowest list and error list; monitoring
// endpoints are only counted per endpoint, and /status + /stats are not counted at all.
@Field final Object STATS_LOCK = new Object()
@Field Map STATS = null
@Field final java.util.concurrent.atomic.AtomicLong REQUEST_SEQ = new java.util.concurrent.atomic.AtomicLong(0)
@Field List WORK_ENDPOINTS =['/query/', '/queryfile/', '/execute/', '/executeps/', '/meta/', '/eval']
// the monitoring/admin calls Groovy Manager itself makes - never counted
@Field List UNCOUNTED_ENDPOINTS = ['/status', '/stats', '/errors', '/cancel']
@Field int  ERROR_LOG_MAX = 200
@Field int  STATS_MAX_USERS = 500     // distinct callers tracked in by_user until the next reset

//---------- begin function resetStats
/**
* @describe clears all request statistics and restarts the "since" clock
* @return void
* @usage
*	resetStats()
*/
void resetStats() {
    synchronized (STATS_LOCK) {
        STATS = [
            since      : System.currentTimeMillis(),
            totals     : [requests: 0L, errors: 0L, total_ms: 0L],
            by_endpoint: [:],
            by_db      : [:],
            by_user    : [:],     // work requests per caller (X-WaSQL-User)
            minute_n   : new long[60],     // requests per minute, ring buffer
            minute_key : new long[60],     // which epoch-minute each slot holds
            slowest    : [],
            error_log  : []     // last ERROR_LOG_MAX failures, every counted endpoint, oldest first
        ]
    }
}

//---------- begin function bumpCounter
/**
* @describe adds one finished request to a named counter in a stats map (caller holds STATS_LOCK)
* @param params map Map, key string, ms long, failed boolean
* @return void
*/
void bumpCounter(Map map, String key, long ms, boolean failed) {
    def c = map[key]
    if (c == null) { c = [count: 0L, errors: 0L, total_ms: 0L, max_ms: 0L, last_at: 0L]; map[key] = c }
    c.count++
    if (failed) c.errors++
    c.total_ms += ms
    if (ms > c.max_ms) c.max_ms = ms
    c.last_at = System.currentTimeMillis()
}

//---------- begin function recordStats
/**
* @describe records a finished request in STATS - called from route()'s finally block
* @param params entry Map, ms long
*	entry: the request's INFLIGHT entry (ctx, path, detail, code, error)
*	ms: how long the request took
* @return void
*/
void recordStats(Map entry, long ms) {
    String ctx = entry.ctx
    if (ctx in UNCOUNTED_ENDPOINTS) return
    int code = (entry.code ?: 0) as int
    boolean failed = (code == 0 || code >= 400)
    String endpoint = ctx.length() > 1 ? ctx.replaceAll('/$', '') : ctx
    synchronized (STATS_LOCK) {
        if (STATS == null) return
        bumpCounter(STATS.by_endpoint, endpoint, ms, failed)
        String db = ''
        if (ctx.endsWith('/') && entry.path.length() > ctx.length()) {
            try { db = URLDecoder.decode(entry.path.substring(ctx.length()), 'UTF-8').trim() } catch (Exception ignored) {}
        }
        def rec = [at: System.currentTimeMillis(), endpoint: endpoint, db: db, user: entry.user ?: '', host: entry.host ?: '', ms: ms, code: code, detail: entry.detail ?: '']
        if (failed) {
            rec.error = (entry.error ?: (code == 0 ? 'no response sent (handler died)' : "HTTP ${code}")).toString()
            STATS.error_log << rec
            if (STATS.error_log.size() > ERROR_LOG_MAX) STATS.error_log = STATS.error_log.drop(STATS.error_log.size() - ERROR_LOG_MAX)
        }
        if (!(ctx in WORK_ENDPOINTS)) return
        STATS.totals.requests++
        if (failed) STATS.totals.errors++
        STATS.totals.total_ms += ms
        long minute = System.currentTimeMillis().intdiv(60000L)
        int slot = (int) (minute % 60)
        if (STATS.minute_key[slot] != minute) { STATS.minute_key[slot] = minute; STATS.minute_n[slot] = 0L }
        STATS.minute_n[slot]++
        // the db name comes from the URL and the user from a header, both caller-controlled (and recorded even for
        // requests that failed authentication) - only count configured databases and cap the user list, so junk
        // names cannot grow these maps without bound
        if (db && DATABASE.containsKey(db)) bumpCounter(STATS.by_db, db, ms, failed)
        if (entry.user && (STATS.by_user.containsKey(entry.user) || STATS.by_user.size() < STATS_MAX_USERS)) bumpCounter(STATS.by_user, entry.user as String, ms, failed)
        STATS.slowest << rec
        STATS.slowest.sort { -it.ms }
        if (STATS.slowest.size() > 10) STATS.slowest = STATS.slowest.take(10)
    }
}

//---------- begin function statsSnapshot
/**
* @describe a JSON-ready copy of STATS: totals with averages and 1/5/15/60-minute request counts, per-endpoint and per-database counters (busiest first), slowest requests and recent errors (newest first)
* @return map
* @usage
*	respond(ex, 200, JSON.toJson(statsSnapshot()))
*/
Map statsSnapshot() {
    synchronized (STATS_LOCK) {
        long now = System.currentTimeMillis()
        long minute = now.intdiv(60000L)
        def lastN = { int n ->
            long sum = 0L
            for (int i = 0; i < 60; i++) { if (STATS.minute_key[i] > minute - n) sum += STATS.minute_n[i] }
            sum
        }
        def counters = { Map m ->
            m.collect { k, c -> [name: k, count: c.count, errors: c.errors, avg_ms: c.count ? c.total_ms.intdiv(c.count) : 0, max_ms: c.max_ms, total_ms: c.total_ms, last_at: c.last_at] }
             .sort { -it.count }
        }
        def t = STATS.totals
        return [
            status     : 'ok',
            since      : STATS.since,
            now        : now,
            totals     : [requests: t.requests, errors: t.errors, avg_ms: t.requests ? t.total_ms.intdiv(t.requests) : 0, users: STATS.by_user.size(),
                          last_1m: lastN(1), last_5m: lastN(5), last_15m: lastN(15), last_60m: lastN(60)],
            by_endpoint: counters(STATS.by_endpoint),
            by_db      : counters(STATS.by_db),
            by_user    : counters(STATS.by_user),
            slowest    : STATS.slowest.collect { it.clone() },
            errors     : STATS.error_log.takeRight(10).reverse().collect { it.clone() },
            error_log_size: STATS.error_log.size()
        ]
    }
}

//---------- begin function errorsMatching
/**
* @describe the error log (newest first) filtered by endpoint, database and/or user - for the error popups in Groovy Manager
* @param params endpoint string, db string
*	endpoint: e.g. '/query' (blank = any)
*	db: database name (blank = any)
* @return map
*	[errors: list, kept: ERROR_LOG_MAX]
* @usage
*	errorsMatching('/query', '')
*/
Map errorsMatching(String endpoint, String db, String user = '') {
    synchronized (STATS_LOCK) {
        def list = STATS.error_log.findAll { e -> (!endpoint || e.endpoint == endpoint) && (!db || e.db == db) && (!user || e.user == user) }
        return [status: 'ok', errors: list.reverse().collect { it.clone() }, kept: ERROR_LOG_MAX]
    }
}

//---------- begin function trackDetail
/**
* @describe records what the current request is doing (db name + start of the SQL/script) for the stuck-request watchdog
* @param params detail string
* @return void
* @usage
*	trackDetail("${dbname}: ${query}")
*/
void trackDetail(String detail) {
    def entry = INFLIGHT[Thread.currentThread()]
    if (entry != null && detail != null) entry.detail = detail.replaceAll(/\s+/, ' ').trim().take(100)
}

//---------- begin function cleanIdentity
/**
* @describe reduces a caller-supplied identity header (user / host) to safe characters so it cannot forge log lines
* @param params value string, max integer
* @return string
*/
String cleanIdentity(String value, int max) {
    if (!value) return ''
    return value.replaceAll(/[^A-Za-z0-9._@:\-]/, '').take(max)
}

//---------- begin function who
/**
* @describe " | user (host)" for log lines - who made the current request (empty if the caller did not say)
* @param params entry Map (optional - defaults to the current thread's request)
* @return string
* @usage
*	log("/query ${dbname} - ${ms}ms${who()}")
*/
String who(Map entry = null) {
    def e = entry ?: INFLIGHT[Thread.currentThread()]
    if (e == null || !e.user) return ''
    return " | ${e.user}${e.host ? ' (' + e.host + ')' : ''}".toString()
}

//---------- begin function trackConnection
/**
* @describe registers a JDBC connection with the current request so cancelRequest can abort it. Driver modules call it from connect() through the wasqlTrackConnection binding variable
* @param params conn java.sql.Connection
* @return void
* @usage
*	trackConnection(sql.connection)
*/
void trackConnection(conn) {
    def entry = INFLIGHT[Thread.currentThread()]
    if (entry != null && conn != null) entry.conns << conn
}

//---------- begin function isCancelled
/**
* @describe true once /cancel has flagged the current thread's request - driver row loops check it via the wasqlCancelled binding variable
* @return boolean
* @usage
*	if (isCancelled()) throw new java.sql.SQLException('request cancelled')
*/
boolean isCancelled() {
    def entry = INFLIGHT[Thread.currentThread()]
    return entry != null && entry.cancelled
}

// ── Optional connection pooling (HikariCP) ───────────────────────────────────────
// OFF unless the <database> tag says pool="1". Every request otherwise opens (and closes) its own connection, which is
// simple and safe but costs a login per query - the dominant cost for a busy site on a remote database. Pooled
// connections are reused across requests and callers, so:
//   * the pool maximum should be at most what the database allows (it defaults to max_connections when that is set);
//   * c-tree (FairCom licenses concurrent sessions) holds licence slots while connections sit idle - leave it unpooled
//     unless you also keep pool_idle_seconds short;
//   * session state a statement leaves behind (SET, USE, temp tables) stays on the connection for the next caller, so
//     the write endpoints (/execute, /executeps) bypass the pool unless pool_writes="1".
// Tag attributes: pool="1", pool_max (default = max_connections, else 20), pool_min_idle (0), pool_idle_seconds (300),
// pool_lifetime_seconds (1800), pool_wait_seconds (30: how long a request waits for a free connection before a 503),
// pool_test_query (only for drivers without JDBC4 isValid()), pool_writes ("1" = also pool /execute and /executeps).
@Field def POOLS = new java.util.concurrent.ConcurrentHashMap<String, Object>()   // "name|fingerprint" -> HikariDataSource
@Field boolean POOL_JAR_WARNED = false

//---------- begin function poolSettings
/**
* @describe the pool settings of a database, or null when the database is not pooled (no pool="1" on its tag)
* @param params params Map - the driver params (the database tag's attributes)
* @return map
*	[max, minIdle, idleMs, lifeMs, waitMs, testQuery, writes] or null
* @usage
*	def s = poolSettings(params)
*/
Map poolSettings(Map params) {
    if (!(params?.pool?.toString()?.trim()?.toLowerCase() in ['1', 'true', 'yes', 'on'])) return null
    def num = { String key, long dflt, long min ->
        def raw = params[key]?.toString()?.trim()
        raw?.isLong() ? Math.max(min, raw.toLong()) : dflt
    }
    def caps = dbSlotLimits(params)
    long dfltMax = caps.db > 0 ? caps.db : 20L
    int max = num('pool_max', dfltMax, 1) as int
    return [
        max      : max,
        minIdle  : Math.min(max, num('pool_min_idle', 0L, 0) as int),
        idleMs   : num('pool_idle_seconds', 300L, 10) * 1000L,
        lifeMs   : num('pool_lifetime_seconds', 1800L, 30) * 1000L,
        waitMs   : num('pool_wait_seconds', 30L, 1) * 1000L,
        testQuery: params.pool_test_query?.toString()?.trim() ?: null,
        writes   : (params.pool_writes?.toString()?.trim() in ['1', 'true', 'yes'])
    ]
}

//---------- begin function openSql
/**
* @describe opens the connection a driver's connect() asks for: borrowed from the database's pool when it is pooled, otherwise a
*	plain new connection (the original behaviour). Either way the result is a groovy.sql.Sql whose close() ends the
*	connection (for a pooled one, returns it to the pool). The write endpoints always get a plain connection unless pool_writes="1".
*	A pool that has no free connection within pool_wait_seconds answers BusyException (HTTP 503).
* @param params url string, props Properties, driverClass string, params Map
* @return object
*	groovy.sql.Sql
* @usage
*	def sql = openSql(url, props, 'org.postgresql.Driver', params)
*/
Sql openSql(String url, Properties props, String driverClass, Map params) {
    def entry = INFLIGHT[Thread.currentThread()]
    def s = poolSettings(params)
    boolean writeCall = entry != null && (entry.ctx in ['/execute/', '/executeps/'])
    if (s == null || (writeCall && !s.writes)) return Sql.newInstance(url, props, driverClass)
    def ds = poolFor(params.name as String, url, props, driverClass, s)
    if (ds == null) return Sql.newInstance(url, props, driverClass)     // HikariCP jar missing - warned once, runs unpooled
    def conn
    try {
        conn = ds.getConnection()
    } catch (java.sql.SQLTransientConnectionException te) {
        if (te.cause != null) throw new java.sql.SQLException("Cannot connect to '${params.name}': ${te.cause.message ?: te.message}".toString(), te.cause)   // a real connect failure
        throw new BusyException("Busy: all ${s.max} pooled connections to '${params.name}' are in use - waited ${s.waitMs.intdiv(1000)}s. Try again shortly; pool_max on the <database> tag in config.xml sets the size (keep it within what the database allows).".toString())
    }
    if (entry != null) entry.pooledDs[conn] = ds
    return new Sql(conn)
}

//---------- begin function poolFor
/**
* @describe the HikariDataSource for a database, created on first use. The pool is keyed by name plus a fingerprint of the URL,
*	credentials and pool settings, so a changed config.xml (after /reload) gets a fresh pool and the old one is retired.
*	HikariCP is looked up by name, so the server still starts when its jar is absent: null + one log line, and the
*	database runs unpooled.
* @param params name string, url string, props Properties, driverClass string, s Map
* @return object
*	HikariDataSource, or null when HikariCP is not on the classpath
*/
def poolFor(String name, String url, Properties props, String driverClass, Map s) {
    def digest = java.security.MessageDigest.getInstance('SHA-256')
    digest.update("${url}|${new TreeMap(props)}|${s}".toString().getBytes('UTF-8'))
    String key = "${name}|${digest.digest().encodeHex().toString().take(16)}".toString()
    def existing = POOLS.get(key)
    if (existing != null) return existing
    Class cfgClass, dsClass
    try {
        cfgClass = Class.forName('com.zaxxer.hikari.HikariConfig')
        dsClass  = Class.forName('com.zaxxer.hikari.HikariDataSource')
    } catch (ClassNotFoundException cnf) {
        if (!POOL_JAR_WARNED) { POOL_JAR_WARNED = true; log("pool=\"1\" is set on '${name}' but HikariCP is not on the classpath (groovy/lib/HikariCP-*.jar, slf4j-api-*.jar) - running unpooled") }
        return null
    }
    def made = null
    synchronized (POOLS) {
        existing = POOLS.get(key)
        if (existing != null) return existing
        def cfg = cfgClass.getDeclaredConstructor().newInstance()
        cfg.poolName = "wasql-${name}".toString()
        cfg.jdbcUrl = url
        cfg.driverClassName = driverClass
        cfg.dataSourceProperties = props
        cfg.maximumPoolSize = s.max
        cfg.minimumIdle = s.minIdle
        cfg.idleTimeout = s.minIdle >= s.max ? 0L : (s.idleMs as long)    // idle reaping only applies when the pool can shrink
        cfg.maxLifetime = s.lifeMs as long
        cfg.connectionTimeout = Math.max(250L, s.waitMs as long)
        cfg.initializationFailTimeout = -1L      // never fail at startup: the pool fills on demand, a down database fails the request instead
        cfg.registerMbeans = false
        if (s.testQuery) cfg.connectionTestQuery = s.testQuery
        made = dsClass.getDeclaredConstructor(cfgClass).newInstance(cfg)
        POOLS.put(key, made)
    }
    log("Pool created for '${name}': max ${s.max}, min idle ${s.minIdle}, idle ${s.idleMs.intdiv(1000)}s, lifetime ${s.lifeMs.intdiv(1000)}s, wait ${s.waitMs.intdiv(1000)}s")
    // retire this database's pools built from an older config (their connections close as their users finish)
    POOLS.keySet().findAll { it.startsWith("${name}|") && it != key }.each { stale -> closePoolAsync(POOLS.remove(stale), "'${name}' config changed") }
    return made
}

//---------- begin function closePoolAsync
/**
* @describe closes a pool on a background thread - HikariDataSource.close() can wait for the pool to wind down, which must not hold up /reload or a request
* @param params ds object, why string
* @return void
*/
void closePoolAsync(ds, String why) {
    if (ds == null) return
    CANCEL_POOL.submit({
        try {
            // HikariDataSource.close() ABORTS connections still borrowed, which would kill queries running when
            // /reload or a config change retired the pool. So first drop the idle ones and wait (up to 60 min) for
            // the borrowed ones to come back. Requests already holding this pool keep working meanwhile; new
            // requests get the new pool. On shutdown there is nothing to wait for.
            if (why != 'shutdown') {
                try { ds.hikariPoolMXBean?.softEvictConnections() } catch (Throwable ignored) {}
                long deadline = System.currentTimeMillis() + 60L * 60_000L
                while (System.currentTimeMillis() < deadline) {
                    int active = 0
                    try { active = (ds.hikariPoolMXBean?.activeConnections ?: 0) as int } catch (Throwable ignored) {}
                    if (active <= 0) break
                    Thread.sleep(1000L)
                }
            }
            ds.close()
            log("Pool closed (${why})")
        } catch (Throwable t) { log("Pool close error: ${t}") }
    } as Runnable)
}

//---------- begin function closeAllPools
/**
* @describe retires every pool - /reload (new config, new pools on demand) and shutdown
* @param params why string
* @return void
*/
void closeAllPools(String why) {
    def all = POOLS.values().toList()
    POOLS.clear()
    all.each { closePoolAsync(it, why) }
}

//---------- begin function poolStatus
/**
* @describe per-pool counts for /status: [db, max, active, idle, total, waiting]
* @return list
*/
List poolStatus() {
    POOLS.collect { String key, ds ->
        def mx = null
        try { mx = ds.hikariPoolMXBean } catch (Throwable ignored) {}
        [db: key.substring(0, key.lastIndexOf('|')), max: ds.maximumPoolSize,
         active: mx?.activeConnections ?: 0, idle: mx?.idleConnections ?: 0, total: mx?.totalConnections ?: 0, waiting: mx?.threadsAwaitingConnection ?: 0]
    }.sort { it.db }
}

// daemon threads that run connection aborts, so a driver that blocks on abort/close cannot hang /cancel
@Field def CANCEL_POOL = java.util.concurrent.Executors.newCachedThreadPool({ Runnable r ->
    def t = new Thread(r, 'wasql-cancel')
    t.daemon = true
    t
} as java.util.concurrent.ThreadFactory)

//---------- begin function forceCloseDriverSockets
/**
* @describe last resort for a cancel: finds the java.net.Socket(s) a JDBC driver holds internally (by reflection,
*	walking the driver's own objects a few levels deep) and closes them. A thread blocked in a socket read is not
*	interruptible, and some drivers' close() waits for the running statement (c-tree: CtreeConnection.close() is
*	synchronized, the socket sits in SQLXApi.clientSocket / CtreeSQLTransportImpl.socket), so this is the only way
*	to free the request thread before the database server answers. Closing is done on CANCEL_POOL, capped at 5s.
*	Only frees OUR side - the database server may finish the statement anyway.
* @param params conn java.sql.Connection - the physical (unwrapped) driver connection
* @return integer
*	number of sockets closed; 0 = none found; -1 = found, but closing them did not finish within 5s
* @usage
*	int killed = forceCloseDriverSockets(conn.unwrap(java.sql.Connection))
*/
int forceCloseDriverSockets(Object conn) {
    if (conn == null) return 0
    def sockets = []
    def seen = java.util.Collections.newSetFromMap(new java.util.IdentityHashMap())
    // Only walk the DRIVER'S OWN classes (same first two package segments as the connection, e.g. 'ctree.jdbc.'),
    // never JDK, Groovy or pool internals - so a reference to some shared object cannot lead to another connection's socket
    def parts = conn.getClass().name.tokenize('.')
    String driverPkg = parts.size() > 2 ? parts.take(2).join('.') + '.' : parts.size() == 2 ? parts[0] + '.' : ''
    def platform = ['java.', 'javax.', 'jdk.', 'sun.', 'com.sun.', 'groovy.', 'org.codehaus.', 'org.apache.groovy.', 'com.zaxxer.']
    def skip = { Class c -> c == null || c.isPrimitive() || c.isArray() || c.isEnum() ||
        !c.name.startsWith(driverPkg) || platform.any { c.name.startsWith(it) } }
    def walk
    walk = { Object o, int depth ->
        if (o == null || depth > 4 || !seen.add(o)) return
        if (o instanceof java.net.Socket) { sockets << o; return }
        if (skip(o.getClass())) return
        for (Class c = o.getClass(); c != null && !skip(c); c = c.superclass) {
            for (java.lang.reflect.Field f : c.declaredFields) {
                if (java.lang.reflect.Modifier.isStatic(f.modifiers) || f.type.isPrimitive()) continue
                try { f.setAccessible(true); walk(f.get(o), depth + 1) } catch (Throwable ignored) {}
            }
        }
    }
    try { walk(conn, 0) } catch (Throwable ignored) {}
    if (!sockets) return 0
    // Socket.close() should not block, but run it off this thread with the same 5s cap so a cancel can never hang
    def future = CANCEL_POOL.submit({
        int n = 0
        sockets.each { s ->
            try { if (!s.isClosed()) { s.close(); n++ } } catch (Throwable ignored) {}
        }
        return n
    } as java.util.concurrent.Callable)
    try { return future.get(5, TimeUnit.SECONDS) as int }
    catch (Throwable ignored) { future.cancel(true); return -1 }
}

//---------- begin function cancelRequest
/**
* @describe cancels an in-flight request: aborts its tracked JDBC connections (Connection.abort, falling back to close - each capped at 5s so a blocking driver cannot hang this call) and interrupts its thread (ends sleeps/waits, e.g. in /eval). The request then fails with "Cancelled from Groovy Manager". Whether a blocked driver read actually ends depends on the driver honouring abort/close
* @param params threadName string, reason string, requestId long
*	threadName: handler thread name from /status, e.g. 'wasql-handler-7'
*	reason: logged and returned to the cancelled request's caller
*	requestId: the request's id from /status (0 = any request on that thread). Thread names are REUSED by the pool, so
*	without it a cancel issued for a request that has since finished would hit whatever that thread is running now
* @return map
*	[cancelled: boolean, thread, id, path, detail, connections: list of per-connection outcomes] or [cancelled: false, error]
* @usage
*	respond(ex, 200, JSON.toJson(cancelRequest('wasql-handler-7', 'Cancelled from Groovy Manager', 42L)))
*/
Map cancelRequest(String threadName, String reason = 'Cancelled from Groovy Manager', long requestId = 0L) {
    def found = INFLIGHT.find { Thread t, Map e -> t.name == threadName }
    if (found == null) return [cancelled: false, error: "No request is running on thread ${threadName} - it may already have finished"]
    Thread t = found.key
    Map e = found.value
    if (requestId > 0 && ((e.id ?: 0) as long) != requestId) {
        return [cancelled: false, error: "Request ${requestId} on thread ${threadName} has already finished - that thread is now running a different request (${e.id}), which was left alone"]
    }
    e.cancelReason = reason
    e.cancelled = true
    def outcomes = []
    (e.conns ?: []).each { conn ->
        // stop as soon as the thread has moved on to another request - its connections are not ours to kill
        if (!INFLIGHT[t].is(e)) { outcomes << 'skipped: request already finished'; return }
        // A POOLED connection must never simply be close()d: that hands it back to the pool while its query is still
        // running, and the next caller would be given a busy connection. So tell the pool to discard it, then kill the
        // physical connection underneath the pool's wrapper. A pooled connection this request has already returned
        // (isClosed) is left alone - it may be in use by someone else by now. Once evicted, Hikari never hands that
        // physical connection out again, so killing it is safe; if the eviction did not succeed, it is not touched.
        def pool = e.pooledDs?.get(conn)
        def target = conn
        boolean pooled = pool != null
        if (pooled) {
            try {
                if (conn.isClosed()) return
                pool.evictConnection(conn)
                target = conn.unwrap(java.sql.Connection)
            } catch (Throwable ex) {
                outcomes << "skipped pooled connection: could not evict it (${ex.message})".toString()
                return
            }
        }
        // abort, then close as well: some drivers (c-tree) accept abort() without stopping anything
        def future = CANCEL_POOL.submit({
            def done = []
            try { target.abort(CANCEL_POOL); done << 'aborted' } catch (Throwable notSupported) {}
            try { target.close(); done << 'closed' } catch (Throwable c) { if (!done) done << "close failed: ${c.message}".toString() }
            return done ? done.join('+') : 'abort and close both unsupported'
        } as java.util.concurrent.Callable)
        try { outcomes << future.get(5, TimeUnit.SECONDS) }
        catch (java.util.concurrent.TimeoutException te) {
            future.cancel(true)     // don't leave the abort task holding a CANCEL_POOL thread forever
            // abort/close is stuck behind the running query (c-tree's close() is synchronized with executeDirect), so
            // the query thread is still blocked in a socket read that an interrupt cannot end. Close the driver's own
            // socket underneath it: the blocked read throws at once and the request unwinds. Re-check first - those
            // 5 seconds are long enough for the request to have finished and the thread to be serving someone else.
            if (!INFLIGHT[t].is(e) || (pooled && conn.isClosed())) {
                outcomes << 'driver did not release the connection within 5s - request finished meanwhile, socket left alone'
                return
            }
            int killed = forceCloseDriverSockets(target)
            outcomes << (killed > 0 ? "driver did not release the connection within 5s - socket force-closed (${killed})".toString()
                       : killed < 0 ? 'driver did not release the connection within 5s - socket close also timed out'
                       :              'driver did not release the connection within 5s - no driver socket found')
        }
        catch (Exception x) { outcomes << "failed: ${x.message}".toString() }
    }
    // Interrupt only as a fallback - when no connection could be aborted/closed (e.g. /eval, or nothing tracked).
    // An aborted connection already makes the driver throw, and an interrupt flag left set on the handler thread
    // would close the HTTP socket when the error response is written (NIO ClosedByInterruptException), so the
    // caller got "Empty reply from server" instead of the cancelled error. respondAs also clears the flag.
    boolean released = outcomes.any { it.contains('aborted') || it.contains('+closed') || it == 'closed' || it.contains('force-closed') }
    boolean interrupted = false
    if (!released && INFLIGHT[t].is(e)) {     // only if the thread is still on THIS request
        t.interrupt()
        interrupted = true
    }
    log("CANCEL (${reason}) for ${threadName}#${e.id}:${e.path}${who(e)}${e.detail ? ' | ' + e.detail : ''} | connections: ${outcomes ? outcomes.join(', ') : 'none tracked'}${interrupted ? ' | thread interrupted' : ''}")
    [cancelled: true, thread: threadName, id: e.id, path: e.path, detail: e.detail, connections: outcomes, interrupted: interrupted]
}

//---------- begin function filteredStack
/**
* @describe a thread's current stack with Groovy/JVM call-dispatch plumbing removed, so the frames shown are real code (driver, socket, script)
* @param params t Thread, max integer
*	max: number of frames to return
* @return list
*	stack frame strings
* @usage
*	filteredStack(t, 25).each { sb << "\n        at ${it}" }
*/
List filteredStack(Thread t, int max) {
    t.stackTrace.findAll { f ->
        !(f.className.startsWith('java.lang.invoke.') || f.className.startsWith('org.codehaus.groovy.vmplugin.')
          || f.className.startsWith('org.codehaus.groovy.runtime.callsite.') || f.className.startsWith('jdk.internal.reflect.')
          || f.className.startsWith('sun.reflect.'))
    }.take(max).collect { it.toString() }
}

//---------- begin function reportStuckRequests
/**
* @describe called by the watchdog every minute - logs each request running longer than STUCK_MS once, with its thread's stack trace, plus thread-pool usage while any are stuck
* @return void
* @usage
*	reportStuckRequests()
*/
void reportStuckRequests() {
    if (STUCK_MS <= 0) return
    long now = System.currentTimeMillis()
    int stuck = 0
    INFLIGHT.each { Thread t, Map e ->
        long ms = now - (e.started as long)
        if (ms < stuckThresholdMs(e)) return
        stuck++
        if (e.reported) return
        e.reported = true
        int callerWait = (e.timeout ?: 0) as int
        def sb = new StringBuilder()
        sb << "STUCK request on ${t.name} for ${ms / 60000 as long} min: ${e.path}${who(e)}"
        // past the caller's own timeout = the caller has already given up; the result can no longer be delivered
        if (callerWait > 0) sb << " | caller gave up after ${callerWait}s - still running for nobody"
        if (e.phase) sb << " | ${e.phase}"
        if (e.detail) sb << " | ${e.detail}"
        sb << " | state=${t.state}"
        filteredStack(t, 25).each { sb << "\n        at ${it}" }
        log(sb.toString())
    }
    if (stuck > 0 && poolRef != null) {
        log("STUCK summary: ${stuck} request(s) past their stuck threshold | threads busy ${poolRef.activeCount}/${poolRef.maximumPoolSize} | queued ${poolRef.queue.size()}")
    }
}

//---------- begin function autoCancelAbandoned
/**
* @describe called by the watchdog every minute - cancels each request still running AUTOCANCEL_GRACE_MS after its caller's
*	own timeout (X-WaSQL-Timeout), once per request. The caller has already hung up, so the result can never be delivered;
*	without this a c-tree query (its driver ignores setQueryTimeout) runs on for nobody, holding a licence slot and a thread.
*	Requests without a caller timeout are never auto-cancelled.
* @return void
* @usage
*	autoCancelAbandoned()
*/
void autoCancelAbandoned() {
    if (AUTOCANCEL_GRACE_MS <= 0) return
    long now = System.currentTimeMillis()
    // collect first, cancel after. Each cancel matches on the request id (thread names are reused by the pool), and
    // runs on CANCEL_POOL: cancelRequest can block 10s+ per connection, which must not stall this watchdog thread
    // (stuck reports, log trimming and idle shutdown all run on it).
    def abandoned = []
    INFLIGHT.each { Thread t, Map e ->
        long callerMs = ((e.timeout ?: 0) as long) * 1000L
        if (callerMs <= 0 || e.cancelled || e.autoCancelTried) return
        if (now - (e.started as long) < callerMs + AUTOCANCEL_GRACE_MS) return
        e.autoCancelTried = true
        abandoned << [name: t.name, id: (e.id ?: 0) as long, timeout: e.timeout]
    }
    abandoned.each { a ->
        CANCEL_POOL.submit({
            try { cancelRequest(a.name as String, "Auto-cancelled: caller gave up after ${a.timeout}s".toString(), a.id as long) }
            catch (Throwable x) { log("Auto-cancel error for ${a.name}#${a.id}: ${x}") }
        } as Runnable)
    }
}

//---------- begin function stuckThresholdMs
/**
* @describe how long a request may run before the watchdog reports it stuck: the caller's own timeout (X-WaSQL-Timeout)
*	when it sent one and that is longer than STUCK_MS, otherwise STUCK_MS - so a query a caller expects to run 30 minutes
*	is not reported at 5, but one still running after its caller gave up always is
* @param params e Map
*	e: the in-flight entry
* @return integer
*	milliseconds
* @usage
*	if (ms >= stuckThresholdMs(e)) ...
*/
long stuckThresholdMs(Map e) {
    long callerMs = ((e.timeout ?: 0) as long) * 1000L
    return Math.max(STUCK_MS, callerMs)
}

//---------- begin function trimLogIfNeeded
/**
* @describe called by the watchdog every minute - rolling log: when LOG_FILE exceeds LOG_MAX_BYTES, drops the oldest lines and keeps the newest half (LOG_MAX_BYTES/2), rewritten in place.
*	Linux/macOS only: the launcher opens the log in append mode there, so writes after the trim land at the new end. Windows trims only at launch (in PHP).
* @return void
* @usage
*	trimLogIfNeeded()
*/
void trimLogIfNeeded() {
    if (LOG_FILE == null || LOG_MAX_BYTES <= 0) return
    if (System.getProperty('os.name').toLowerCase().contains('windows')) return
    if (!LOG_FILE.isFile() || LOG_FILE.length() <= LOG_MAX_BYTES) return
    long keep = LOG_MAX_BYTES.intdiv(2)
    long dropped
    synchronized (LOG_LOCK) {
        System.err.flush()
        System.out.flush()
        new RandomAccessFile(LOG_FILE, 'rw').withCloseable { raf ->
            long len = raf.length()
            if (len <= LOG_MAX_BYTES) { dropped = 0; return }
            // read the newest `keep` bytes, then start at the first full line
            byte[] tail = new byte[(int) keep]
            raf.seek(len - keep)
            raf.readFully(tail)
            int start = 0
            while (start < tail.length && tail[start] != (byte) 10) start++
            start = Math.min(start + 1, tail.length)
            // rewrite in place: the launcher opened the log in append mode, so the
            // server's later writes land at the new end of the file
            raf.setLength(0)
            raf.seek(0)
            raf.write(tail, start, tail.length - start)
            dropped = len - (tail.length - start)
        }
    }
    if (dropped > 0) log("Log trimmed: dropped the oldest ${dropped.intdiv(1024)} KB to stay under ${LOG_MAX_BYTES.intdiv(1048576)} MB")
}

// ── Initialise ────────────────────────────────────────────────────────────────

// Write the pid file and register cleanup BEFORE the (slow) module preload so the
// launching process can detect that the JVM is alive during startup. If we waited
// until just before server.start(), a caller polling for liveness would see no pid
// file for the entire compile phase and wrongly conclude the process had crashed.
// The hook runs when the JVM exits - after doShutdown has freed the port, so a new server may already own these paths.
Runtime.runtime.addShutdownHook(new Thread({ deleteIfOwn(PID_FILE, PID); deleteIfOwn(TOKEN_FILE, TOKEN) }))
PID_FILE.text = "${PID}\n"

// Log the Groovy and Java versions first thing — makes version-mismatch bugs
// (e.g. a Java 9+ API called on a Java 8 JVM) obvious straight from the log.
log("Groovy ${GroovySystem.version} | Java ${System.getProperty('java.version')} " +
    "(${System.getProperty('java.vm.name')} ${System.getProperty('java.vm.version')}) | " +
    "${System.getProperty('java.home')}")

def cfg = loadModule('config')
DATABASE = caseInsensitiveDbMap(cfg.DATABASE as Map)

def jarAvailableCache = [:] as HashMap  // modName → Boolean
def missingJarDrivers = [] as LinkedHashSet

DATABASE.each { dbname, dbconf ->
    def dbtype  = (dbconf.dbtype ?: '').toLowerCase()
    def modName = DRIVER_MAP.find { k, _ -> dbtype.startsWith(k) }?.value
    if (modName) {
        boolean jarOk = jarAvailableCache.computeIfAbsent(modName) { n ->
            def cls = DRIVER_CLASS_MAP[n]
            if (!cls) return true
            try { Class.forName(cls); return true }
            catch (ClassNotFoundException ignored) { return false }
        }
        if (!jarOk) {
            missingJarDrivers << modName
            return
        }
        try {
            loadModule(modName)
            log("Pre-loaded '${modName}' for database '${dbname}'")
        } catch (Exception e) {
            log("Warning: driver '${modName}' not available - skipping database '${dbname}'")
        }
    } else {
        log("Warning: no driver mapped for dbtype='${dbtype}' (database '${dbname}')")
    }
}
if (missingJarDrivers) log("Skipped (jar not found): ${missingJarDrivers.sort().join(', ')}")

try { loadModule('common'); log("Pre-loaded 'common'") } catch (Exception e) { log("Warning: could not pre-load common - ${e.message}") }
try { loadModule('db');     log("Pre-loaded 'db'")     } catch (Exception e) { log("Warning: could not pre-load db - ${e.message}") }

log("Ready: ${modules.size()} module(s) - ${modules.keySet().sort().join(', ')}")

// Suppress groovy.sql WARNING logs — errors are returned as JSON; stack traces are noise.
// Must run AFTER modules are loaded so groovy.sql.Sql's static LOG field holds a strong
// reference to the logger, preventing it from being GC'd and recreated with default settings.
['groovy.sql', 'groovy.sql.Sql'].each { name ->
    java.util.logging.Logger.getLogger(name).with {
        level             = java.util.logging.Level.OFF
        useParentHandlers = false
    }
}

// ── HTTP server ────────────────────────────────────────────────────────────────

def server    = HttpServer.create(new InetSocketAddress('127.0.0.1', PORT), 256)
def scheduler = Executors.newSingleThreadScheduledExecutor()

// Bounded thread pool — prevents unbounded thread growth under sustained load.
// CallerRunsPolicy applies backpressure when the queue is full rather than dropping requests.
def scriptCL    = getClass().classLoader
def threadCount = new java.util.concurrent.atomic.AtomicInteger(0)
//---------- begin function threadFactory
/**
* @describe thread factory for the request thread pool - names each thread and pins the script's class loader as its context class loader
* @param params r Runnable
* @return object
*	a configured, unstarted handler thread
*/
def threadFactory = { Runnable r ->
    def t = new Thread(r, "wasql-handler-${threadCount.incrementAndGet()}")
    t.contextClassLoader = scriptCL
    return t
} as java.util.concurrent.ThreadFactory
// When every thread is busy AND the queue is full, the request runs on a one-off overflow thread. It must NOT use
// CallerRunsPolicy (as it used to): the "caller" is the HttpServer's single dispatcher thread, so one 30-minute query
// run there stopped the server accepting ANY request - /ping and /status included - until it finished.
// Overflow threads are capped (OVERFLOW_MAX): past that, the request gets a short-lived "shed" thread whose only job is
// to answer 503 (see route()) - otherwise a pile-up behind slow c-tree queries spawns threads until the JVM dies.
def overflowCount  = new java.util.concurrent.atomic.AtomicInteger(0)
def overflowActive = new java.util.concurrent.atomic.AtomicInteger(0)
def lastShedLog    = new java.util.concurrent.atomic.AtomicLong(0)
def overflowPolicy = { Runnable r, java.util.concurrent.ThreadPoolExecutor p ->
    Thread t
    if (overflowActive.incrementAndGet() > OVERFLOW_MAX) {
        overflowActive.decrementAndGet()
        t = new Thread(r, "wasql-shed-${overflowCount.incrementAndGet()}")
        long now = System.currentTimeMillis(), prev = lastShedLog.get()
        if (now - prev >= 60000L && lastShedLog.compareAndSet(prev, now)) {
            log("Thread pool AND overflow full (${p.maximumPoolSize} threads busy, ${p.queue.size()} queued, ${OVERFLOW_MAX} overflow) - answering new requests 503 (logged at most once a minute)")
        }
    } else {
        t = new Thread({ try { r.run() } finally { overflowActive.decrementAndGet() } } as Runnable, "wasql-overflow-${overflowCount.incrementAndGet()}")
        log("Thread pool full (${p.maximumPoolSize} threads busy, ${p.queue.size()} queued) - running a request on overflow thread ${t.name} (${overflowActive.get()}/${OVERFLOW_MAX})")
    }
    t.contextClassLoader = scriptCL
    t.daemon = true
    t.start()
} as java.util.concurrent.RejectedExecutionHandler
def pool = new java.util.concurrent.ThreadPoolExecutor(
    THREADS, THREADS, 60L, TimeUnit.SECONDS,
    new java.util.concurrent.LinkedBlockingQueue<Runnable>(512),
    threadFactory,
    overflowPolicy
)
pool.allowCoreThreadTimeOut(true)   // idle threads exit after 60s - a large pool costs nothing while quiet
server.setExecutor(pool)

serverRef    = server
schedulerRef = scheduler
poolRef      = pool
resetStats()

// ── Endpoints ─────────────────────────────────────────────────────────────────

// GET /ping
route('/ping') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    lastActivity.set(System.currentTimeMillis())
    try {
        respond(ex, 200, JsonOutput.toJson([
            status : 'ok',
            pid    : PID,
            uptime : System.currentTimeMillis() - startedAt,
            modules: modules.keySet().sort()
        ]))
    } catch (Exception e) {
        // through log() (holds LOG_LOCK), never a raw printStackTrace - an unlocked stderr write during a log trim is lost
        log("/ping error: ${e}")
    }
}

// GET /status  — everything the WaSQL admin "Groovy Manager" page shows: versions, config,
// thread-pool usage, JVM memory and every in-flight request (with its filtered stack).
// Deliberately does NOT update lastActivity: a monitoring page left open must not keep an
// otherwise idle server alive past its idle timeout.
route('/status') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    try {
        def self = Thread.currentThread()
        long now = System.currentTimeMillis()
        def rt = Runtime.runtime
        def inflight = INFLIGHT.findAll { t, e -> t != self }.collect { Thread t, Map e ->
            long age = now - (e.started as long)
            [
                thread: t.name,
                id    : (e.id ?: 0) as long,                    // pass to /cancel?thread=..&id=.. so a stale screen cannot cancel a newer request
                user  : e.user ?: '',
                host  : e.host ?: '',
                path  : e.path,
                detail: e.detail,
                age_ms: age,
                timeout_s: (e.timeout ?: 0) as int,
                phase : e.phase ?: '',                          // e.g. "waiting for a free connection to X" (withDbSlot)
                slot_wait_ms: (e.slot_wait_ms ?: 0) as long,
                state : t.state.toString(),
                stuck : (STUCK_MS > 0 && age >= stuckThresholdMs(e)),
                stack : filteredStack(t, 25)
            ]
        }.sort { -it.age_ms }
        respond(ex, 200, JSON.toJson([
            status   : 'ok',
            pid      : PID,
            started  : startedAt,
            uptime_ms: now - startedAt,
            idle_ms  : now - lastActivity.get(),
            versions : [
                groovy   : GroovySystem.version,
                java     : System.getProperty('java.version'),
                java_vm  : "${System.getProperty('java.vm.name')} ${System.getProperty('java.vm.version')}".toString(),
                java_home: System.getProperty('java.home'),
                os       : "${System.getProperty('os.name')} ${System.getProperty('os.version')}".toString()
            ],
            config   : [
                port         : PORT,
                threads      : THREADS,
                queue_cap    : 512,
                max_body_mb  : MAX_BODY_MB,
                idle_minutes : IDLE_TIMEOUT_MS.intdiv(60000),
                stuck_minutes: STUCK_MS.intdiv(60000),
                log_file     : LOG_FILE?.path,
                log_max_mb   : LOG_MAX_BYTES.intdiv(1048576),
                script_dir   : SCRIPT_DIR
            ],
            pool     : poolRef == null ? null : [
                active   : Math.max(0, poolRef.activeCount - 1),   // minus this /status request itself
                max      : poolRef.maximumPoolSize,
                largest  : poolRef.largestPoolSize,
                queued   : poolRef.queue.size(),
                completed: poolRef.completedTaskCount
            ],
            // connection caps per database (withDbSlot): max, in use, waiting
            slots    : slotStatus(),
            // connection pools (databases with pool="1"): size limit, borrowed, idle, open, and requests waiting for one
            pools    : poolStatus(),
            ctree_max_connections_default: DEFAULT_CTREE_MAX_CONN,
            memory   : [
                used_mb : (rt.totalMemory() - rt.freeMemory()).intdiv(1048576),
                total_mb: rt.totalMemory().intdiv(1048576),
                max_mb  : rt.maxMemory().intdiv(1048576)
            ],
            modules  : modules.keySet().sort(),
            inflight : inflight
        ]))
    } catch (Exception e) {
        log("/status error: ${e.message}")
        try { respond(ex, 500, wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// GET /stats[?reset=1]  — request statistics since start (or the last reset): totals, requests in
// the last 1/5/15/60 min, per-endpoint and per-database counters, slowest 10, last 10 errors.
// Like /status it does not count as activity for the idle timeout.
route('/stats') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    try {
        if (queryParams(ex).reset in ['1', 'true']) {
            resetStats()
            log('Stats reset')
        }
        respond(ex, 200, JSON.toJson(statsSnapshot()))
    } catch (Exception e) {
        log("/stats error: ${e.message}")
        try { respond(ex, 500, wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// GET /errors[?endpoint=/query][&db=name]  — the error log (last 200 failures, newest first), filtered
route('/errors') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    try {
        def q = queryParams(ex)
        respond(ex, 200, JSON.toJson(errorsMatching((q.endpoint ?: '').trim(), (q.db ?: '').trim(), (q.user ?: '').trim())))
    } catch (Exception e) {
        log("/errors error: ${e.message}")
        try { respond(ex, 500, wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// GET/POST /cancel?thread=wasql-handler-N  — cancel an in-flight request (see cancelRequest)
route('/cancel') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    try {
        def qp = queryParams(ex)
        def thread = (qp.thread ?: '').trim()
        if (!thread) throw new IllegalArgumentException("thread is required, e.g. /cancel?thread=wasql-handler-7&id=42")
        def idStr = (qp.id ?: '').trim()
        long requestId = idStr.isLong() ? idStr.toLong() : 0L     // id from /status: never cancels a newer request on a reused thread
        respond(ex, 200, JSON.toJson(cancelRequest(thread, 'Cancelled from Groovy Manager', requestId)))
    } catch (Exception e) {
        log("/cancel error: ${e.message}")
        try { respond(ex, errorCode(e), wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// POST /query/{dbname}  — body is raw SQL, returns queryResults as JSON
// With request header X-WaSQL-Stream: 1 (sent by PHP's dbGroovyQueryResults) the rows are streamed as NDJSON while they
// are read - see RowStream - so a big result set is never held in the server's memory. Without the header (older PHP
// cores, curl by hand) the whole result is returned as one { "success": true, "data": [...] } document, as before.
route('/query/') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    lastActivity.set(System.currentTimeMillis())
    RowStream stream = null
    try {
        def t0     = System.currentTimeMillis()
        def dbname = pathParam(ex, '/query/')
        def query  = readBody(ex)
        if (!dbname) throw new IllegalArgumentException("URL must be /query/{dbname}")
        if (!query)  throw new IllegalArgumentException("Request body must contain a SQL query")
        trackDetail("${dbname}: ${query}")
        def drv    = resolveDriver(dbname)
        if ((ex.requestHeaders.getFirst('X-WaSQL-Stream') ?: '').trim() == '1') {
            stream = new RowStream(ex, JSON, { IOException ioe, String when -> clientGone(ex, ioe, when) })
            def sink = stream
            withDbSlot(dbname) {
                def result = drv.driver.queryResults(query, callerTimeout(drv.params) + [format: 'list', rowsink: sink])
                // a driver without rowsink support hands back a plain list - send it through the stream all the same
                if (result instanceof List) result.each { sink << it }
            }
            stream.finish()
            def entry = INFLIGHT[Thread.currentThread()]
            if (entry != null) entry.code = 200
            log("/query ${dbname} - ${stream.count} rows streamed ${System.currentTimeMillis()-t0}ms${who()}")
        } else {
            def result = withDbSlot(dbname) { drv.driver.queryResults(query, callerTimeout(drv.params) + [format: 'list']) }
            respond(ex, 200, wrapOk(result))
            log("/query ${dbname} - ${result instanceof List ? result.size() + ' rows' : ''} ${System.currentTimeMillis()-t0}ms${who()}")
        }
    } catch (Exception e) {
        def entry = INFLIGHT[Thread.currentThread()]
        // a driver whose connection was aborted by /cancel can fail with a bare NullPointerException (c-tree does) - say what really happened
        def msg = entry?.cancelled ? "${entry.cancelReason ?: 'Cancelled from Groovy Manager'}${e.message ? ' (' + e.message + ')' : ''}".toString()
                                   : (e.message ?: e.class.simpleName).toString()
        log("/query error: ${msg}${who()}")
        if (stream != null && stream.started) {
            // rows already went out with a 200 - report the failure in-stream so the caller discards them
            if (entry == null || !entry.clientGone) {
                if (entry != null) { entry.code = 500; entry.error = msg.replaceAll(/\s+/, ' ').trim().take(300) }
                stream.fail(msg)
            }
        } else {
            try { respond(ex, errorCode(e), wrapErr(e.message)) } catch (Exception ignored) {}
        }
    }
}

// POST /queryfile/{dbname}  — body is JSON { "query":"...", "filename":"...", optional tuning }
// Streams the result set straight to a CSV file on disk (driver-side) instead of
// returning rows in the response — use for large result sets. The driver's
// queryResults(...) writes the file and returns its path; we echo that back as
// { filename: "..." }. PHP counts the rows from the file it now owns.
route('/queryfile/') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    lastActivity.set(System.currentTimeMillis())
    def req = null
    long requestStartedAt = System.currentTimeMillis() - 1000L   // a second of slack for coarse file-system timestamps
    try {
        def t0     = System.currentTimeMillis()
        def dbname = pathParam(ex, '/queryfile/')
        req        = new JsonSlurper().parseText(readBody(ex))
        if (!dbname)       throw new IllegalArgumentException("URL must be /queryfile/{dbname}")
        if (!req.query)    throw new IllegalArgumentException("Body must include 'query'")
        if (!req.filename) throw new IllegalArgumentException("Body must include 'filename'")
        req.filename = checkQueryFilePath(req.filename as String)    // throws unless under an allowed folder
        trackDetail("${dbname}: ${req.query}")
        def drv   = resolveDriver(dbname)
        def extra = [filename: req.filename as String]
        if (req.fetchsize  != null) extra.fetchsize  = req.fetchsize as int
        if (req.batchsize  != null) extra.batchsize  = req.batchsize as int
        if (req.skiperrors != null) extra.skiperrors = req.skiperrors as boolean
        def result = withDbSlot(dbname) { drv.driver.queryResults(req.query as String, callerTimeout(drv.params) + extra) }
        respond(ex, 200, wrapOk([filename: result]))
        log("/queryfile ${dbname} -> ${result} ${System.currentTimeMillis()-t0}ms${who()}")
    } catch (Exception e) {
        log("/queryfile error: ${e.message}${who()}")
        // a failed or cancelled query leaves a half-written CSV - remove it so it cannot be mistaken for a result.
        // Only a file this request wrote (modified since it started): a failure before the driver opened the file must
        // not delete an older, good file the caller reuses under the same name. Never a path that failed the folder check.
        if (req?.filename && !(e instanceof SecurityException)) {
            try {
                def partial = new File(req.filename as String)
                if (partial.isFile() && partial.lastModified() >= requestStartedAt && partial.delete()) log("/queryfile removed partial file ${req.filename}")
            } catch (Exception ignored) {}
        }
        try { respond(ex, errorCode(e), wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// GET /meta/{dbname}?op=tables|columns|indexes|ddl[&table=..&schema=..]
// ODBC-free schema introspection via JDBC DatabaseMetaData. Blank schema = all schemas.
route('/meta/') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    lastActivity.set(System.currentTimeMillis())
    try {
        def t0     = System.currentTimeMillis()
        def dbname = pathParam(ex, '/meta/')
        if (!dbname) throw new IllegalArgumentException("URL must be /meta/{dbname}")
        def q      = queryParams(ex)
        def op     = (q.op ?: 'tables').toLowerCase()
        def table  = q.table
        def schema = (q.schema != null && q.schema != '') ? q.schema : null
        trackDetail("${dbname}: meta op=${op}${table ? ' table=' + table : ''}")
        def drv    = resolveDriver(dbname)
        if (!(op in ['tables', 'columns', 'indexes', 'ddl'])) throw new IllegalArgumentException("Unknown meta op: '${op}' (use tables|columns|indexes|ddl)")
        // the connection is opened AND closed while holding a connection slot
        def result = withDbSlot(dbname) {
            def sql = drv.driver.connect(drv.params)
            try {
                def md = sql.connection.metaData
                switch (op) {
                    case 'tables':  return metaTables(md, schema)
                    case 'columns': return metaColumns(sql.connection, md, schema, table)
                    case 'indexes': return metaIndexes(md, schema, table)
                    default:        return metaDDL(sql.connection, md, schema, table)
                }
            } finally {
                try { sql.close() } catch (Exception ignored) {}
            }
        }
        respond(ex, 200, wrapOk(result))
        log("/meta ${dbname} op=${op}${table ? ' table=' + table : ''} - ${System.currentTimeMillis()-t0}ms${who()}")
    } catch (Exception e) {
        log("/meta error: ${e.message}${who()}")
        try { respond(ex, errorCode(e), wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// POST /execute/{dbname}  — body is raw SQL, returns executeSQL as JSON
route('/execute/') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    lastActivity.set(System.currentTimeMillis())
    try {
        def t0     = System.currentTimeMillis()
        def dbname = pathParam(ex, '/execute/')
        def query  = readBody(ex)
        if (!dbname) throw new IllegalArgumentException("URL must be /execute/{dbname}")
        if (!query)  throw new IllegalArgumentException("Request body must contain a SQL statement")
        trackDetail("${dbname}: ${query}")
        def drv    = resolveDriver(dbname)
        def result = withDbSlot(dbname) { drv.driver.executeSQL(query, callerTimeout(drv.params)) }
        respond(ex, 200, wrapOk(result))
        log("/execute ${dbname} - ${System.currentTimeMillis()-t0}ms${who()}")
    } catch (Exception e) {
        log("/execute error: ${e.message}${who()}")
        try { respond(ex, errorCode(e), wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// POST /executeps/{dbname}  — body is JSON { "query": "...", "args": {} }
route('/executeps/') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    lastActivity.set(System.currentTimeMillis())
    try {
        def t0     = System.currentTimeMillis()
        def dbname = pathParam(ex, '/executeps/')
        def req    = new JsonSlurper().parseText(readBody(ex))
        if (!dbname)    throw new IllegalArgumentException("URL must be /executeps/{dbname}")
        if (!req.query) throw new IllegalArgumentException("Body must include 'query'")
        trackDetail("${dbname}: ${req.query}")
        def drv    = resolveDriver(dbname)
        // drivers bind positional "?" placeholders from a List (executePS(String, List, Map)). A JSON array is passed
        // through as is; a JSON object is bound in its key order (the same rule duckdb's executePS applies).
        // Before, an array was silently replaced by [:] and a Map matched no driver signature at all.
        List args = req.args instanceof List ? (req.args as List)
                  : req.args instanceof Map  ? (req.args as Map).values().toList()
                  : []
        def result
        try {
            result = withDbSlot(dbname) { drv.driver.executePS(req.query as String, args, callerTimeout(drv.params)) }
        } catch (MissingMethodException ignored) {
            throw new UnsupportedOperationException("executePS not implemented for this driver")
        }
        respond(ex, 200, wrapOk(result))
        log("/executeps ${dbname} - ${System.currentTimeMillis()-t0}ms${who()}")
    } catch (Exception e) {
        log("/executeps error: ${e.message}${who()}")
        try { respond(ex, errorCode(e), wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// POST /eval  — body is raw Groovy script
// Runs arbitrary Groovy with db, common, config modules in binding.
// "output" = stdout captured via binding 'out' (PrintWriter per request — fully concurrent).
// "result" = return value of the script.
route('/eval') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    // WASQL_GROOVY_EVAL=0 turns /eval off: it runs arbitrary code for anyone holding the token, so a box that only
    // needs queries should not offer it. Answered after the auth check, so it reveals nothing to a caller without the token.
    if (!EVAL_ENABLED) {
        respond(ex, 403, wrapErr('/eval is disabled on this server (WASQL_GROOVY_EVAL=0)'))
        return
    }
    lastActivity.set(System.currentTimeMillis())
    try {
        def t0     = System.currentTimeMillis()
        def script = readBody(ex)
        if (!script) throw new IllegalArgumentException("Request body must contain a Groovy script")
        trackDetail("eval: ${script}")

        // the script's println output is held in memory until the reply - cap it so a runaway loop cannot exhaust the heap
        def baos    = new CappedOutputStream(EVAL_OUTPUT_MAX_BYTES)
        def capture = new PrintWriter(new OutputStreamWriter(baos, 'UTF-8'), true)

        def binding = new Binding()
        ['db', 'common', 'config'].each { name ->
            def mod = modules[name]
            if (mod) binding.setVariable(name, mod)
        }
        binding.setVariable('DATABASE',   DATABASE)
        binding.setVariable('SCRIPT_DIR', SCRIPT_DIR)
        binding.setVariable('out',        capture)  // println routes here, not System.out

        def result
        def evalErr = null
        try {
            result = new GroovyShell(getClass().classLoader, binding).evaluate(script)
        } catch (Exception e) {
            evalErr = e
        } finally {
            capture.flush()
        }

        def output = baos.toString('UTF-8') + (baos.truncated ? "\n[output truncated at ${EVAL_OUTPUT_MAX_BYTES.intdiv(1048576)} MB]" : '')

        if (evalErr) {
            log("/eval error: ${evalErr.message}${who()}")
            respond(ex, 500, JsonOutput.toJson([success: false, error: evalErr.message, output: output]))
        } else {
            def resultJson
            try   { resultJson = JSON.toJson(result) }
            catch (Exception ignored) { resultJson = JSON.toJson(result?.toString()) }
            respond(ex, 200, "{\"success\":true,\"output\":${JsonOutput.toJson(output)},\"result\":${resultJson}}")
            log("/eval - ${System.currentTimeMillis()-t0}ms${who()}")
        }
    } catch (Exception e) {
        log("/eval error: ${e.message}${who()}")
        try { respond(ex, errorCode(e), wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// GET /databases  — list all configured databases grouped by dbtype
route('/databases') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    lastActivity.set(System.currentTimeMillis())
    try {
        def grouped = [:].withDefault { [] }
        DATABASE.each { dbname, dbconf ->
            def dbtype  = (dbconf.dbtype ?: '').toLowerCase()
            def modName = DRIVER_MAP.find { mk, _ -> dbtype.startsWith(mk) }?.value
            if (modName && modules.containsKey(modName)) {
                grouped[dbtype] << dbname
            }
        }
        def result = grouped.collectEntries { type, names -> [type, names.sort()] }.sort()
        respond(ex, 200, wrapOk(result))
    } catch (Exception e) {
        log("/databases error: ${e.message}")
        try { respond(ex, 500, wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

// GET/POST /reload  — flush module cache; next request recompiles from disk
route('/reload') { HttpExchange ex ->
    if (!checkAuth(ex)) return
    lastActivity.set(System.currentTimeMillis())
    try {
        def cleared = modules.keySet().sort()
        def previousDatabase = DATABASE
        modules.clear()
        cfg = loadModule('config')
        def reloaded = (cfg.DATABASE ?: [:]) as Map
        // config.xml caught mid-edit (or unparseable) loads as NO databases - swapping that in would make every query
        // answer "database not found" until the next reload, so keep the working config and say what happened
        if (reloaded.isEmpty() && !previousDatabase.isEmpty()) {
            log("/reload: config.xml produced no databases (unparseable or mid-edit?) - kept the previous ${previousDatabase.size()} database(s)")
            respond(ex, 500, wrapErr("config.xml produced no <database> entries - not applied, the previous configuration was kept. Check config.xml and reload again."))
            return
        }
        DATABASE = caseInsensitiveDbMap(reloaded)
        // pooled connections carry the old credentials/URLs - retire the pools, they are rebuilt on demand from the new config
        closeAllPools('reload')
        log("Module cache cleared and config reloaded: ${cleared.join(', ') ?: '(none)'}")
        respond(ex, 200, JsonOutput.toJson([status: 'reloaded', cleared: cleared, databases: DATABASE.keySet().sort()]))
    } catch (Exception e) {
        log("/reload error: ${e.message}")
        try { respond(ex, 500, wrapErr(e.message)) } catch (Exception ignored) {}
    }
}

//---------- begin function shutdownHandler
/**
* @describe HTTP handler for POST/GET /shutdown and its /exit alias - acknowledges the request, then triggers a graceful shutdown on a short delay
* @param params ex HttpExchange
* @return void
*/
def shutdownHandler = { HttpExchange ex ->
    if (!checkAuth(ex)) return
    try { respond(ex, 200, JsonOutput.toJson([status: 'shutting down', pid: PID])) } catch (Exception ignored) {}
    Thread.start { Thread.sleep(200); doShutdown("HTTP ${ex.requestURI.path} request") }
}
route('/shutdown', shutdownHandler)
route('/exit',     shutdownHandler)

//---------- begin function buildSpec
/**
* @describe builds the OpenAPI 3.0 specification for the server's endpoints, with the configured database names filled into the dbname path-parameter enums
* @return map
*	the OpenAPI spec, ready to serialize to JSON
* @usage
*	respond(ex, 200, JSON.toJson(buildSpec()))
*/
Closure buildSpec = {
    // /openapi needs no token (the docs page loads it without one), so it must not list the configured database names
    return [
        openapi: '3.0.3',
        info: [
            title  : 'WaSQL Groovy Server',
            version: '1.0.0',
            description: "Persistent Groovy/SQL daemon. Authenticate via the **X-WaSQL-Token** header (value is in groovy/server.token). Port: ${PORT}."
        ],
        servers: [[ url: "http://127.0.0.1:${PORT}" ]],
        components: [
            securitySchemes: [
                TokenAuth: [ type: 'apiKey', in: 'header', name: 'X-WaSQL-Token' ]
            ]
        ],
        security: [[ TokenAuth: [] ]],
        paths: [
            '/databases': [
                get: [
                    summary    : 'List all configured databases grouped by type',
                    operationId: 'databases',
                    responses  : [
                        '200': [ description: 'Databases by type', content: [ 'application/json': [ schema: [ type: 'object', properties: [ success: [type:'boolean'], data: [type:'object', additionalProperties: [type:'array', items:[type:'string']], example: [mysql:['mydb','cms'], postgresql:['analytics']]] ] ] ] ] ]
                    ]
                ]
            ],
            '/ping': [
                get: [
                    summary    : 'Health check',
                    operationId: 'ping',
                    responses  : [
                        '200': [ description: 'Server status', content: [ 'application/json': [ schema: [ type: 'object', properties: [ status: [type:'string'], pid: [type:'string'], uptime: [type:'integer'], modules: [type:'array', items:[type:'string']] ] ] ] ] ]
                    ]
                ]
            ],
            '/status': [
                get: [
                    summary    : 'Monitoring snapshot: versions, config, thread pool, JVM memory and in-flight requests with stacks (does not count as activity for the idle timeout)',
                    operationId: 'status',
                    responses  : [
                        '200': [ description: 'Server status', content: [ 'application/json': [ schema: [ type: 'object', properties: [ status:[type:'string'], pid:[type:'string'], uptime_ms:[type:'integer'], idle_ms:[type:'integer'], versions:[type:'object'], config:[type:'object'], pool:[type:'object'], memory:[type:'object'], modules:[type:'array', items:[type:'string']], inflight:[type:'array', items:[type:'object']] ] ] ] ] ]
                    ]
                ]
            ],
            '/stats': [
                get: [
                    summary    : 'Request statistics since start or last reset: totals, 1/5/15/60-minute counts, per endpoint, per database, slowest 10, last 10 errors',
                    operationId: 'stats',
                    parameters : [[ name: 'reset', in: 'query', required: false, schema: [type:'string', enum:['1']], description: 'reset all counters' ]],
                    responses  : [
                        '200': [ description: 'Statistics', content: [ 'application/json': [ schema: [ type: 'object', properties: [ since:[type:'integer'], totals:[type:'object'], by_endpoint:[type:'array', items:[type:'object']], by_db:[type:'array', items:[type:'object']], slowest:[type:'array', items:[type:'object']], errors:[type:'array', items:[type:'object']] ] ] ] ] ]
                    ]
                ]
            ],
            '/errors': [
                get: [
                    summary    : 'Error log - the last 200 failed requests (any endpoint), newest first, optionally filtered',
                    operationId: 'errors',
                    parameters : [
                        [ name: 'endpoint', in: 'query', required: false, schema: [type:'string'], description: "e.g. /query" ],
                        [ name: 'db', in: 'query', required: false, schema: [type:'string'], description: 'database name' ],
                        [ name: 'user', in: 'query', required: false, schema: [type:'string'], description: 'caller username (X-WaSQL-User)' ]
                    ],
                    responses  : [ '200': [ description: 'Matching errors' ] ]
                ]
            ],
            '/cancel': [
                get: [
                    summary    : 'Cancel an in-flight request: aborts its JDBC connection(s) and interrupts its thread',
                    operationId: 'cancel',
                    parameters : [[ name: 'thread', in: 'query', required: true, schema: [type:'string'], description: 'handler thread name from /status, e.g. wasql-handler-7' ]],
                    responses  : [ '200': [ description: 'Outcome per tracked connection' ], '400': [ description: 'thread missing' ] ]
                ]
            ],
            '/query/{dbname}': [
                post: [
                    summary    : 'Run a SELECT query, returns rows as JSON array',
                    operationId: 'query',
                    parameters : [[ name: 'dbname', in: 'path', required: true, schema: [type:'string'] ]],
                    requestBody: [ required: true, content: [ 'text/plain': [ schema: [type:'string', example:'SELECT * FROM users LIMIT 10'] ] ] ],
                    responses  : [
                        '200': [ description: 'Query results', content: [ 'application/json': [ schema: [ type:'object', properties: [ success:[type:'boolean'], data:[type:'array'] ] ] ] ] ],
                        '400': [ description: 'Bad SQL or missing params' ],
                        '500': [ description: 'Driver / server error' ]
                    ]
                ]
            ],
            '/execute/{dbname}': [
                post: [
                    summary    : 'Execute a non-SELECT statement (INSERT/UPDATE/DELETE/DDL)',
                    operationId: 'execute',
                    parameters : [[ name: 'dbname', in: 'path', required: true, schema: [type:'string'] ]],
                    requestBody: [ required: true, content: [ 'text/plain': [ schema: [type:'string', example:'DELETE FROM sessions WHERE expired = 1'] ] ] ],
                    responses  : [
                        '200': [ description: 'Rows affected', content: [ 'application/json': [ schema: [ type:'object', properties: [ success:[type:'boolean'], data:[type:'integer'] ] ] ] ] ],
                        '400': [ description: 'Bad SQL or missing params' ],
                        '500': [ description: 'Driver / server error' ]
                    ]
                ]
            ],
            '/executeps/{dbname}': [
                post: [
                    summary    : 'Execute a parameterised statement - "?" placeholders bound positionally from args (a JSON array, or an object taken in key order)',
                    operationId: 'executeps',
                    parameters : [[ name: 'dbname', in: 'path', required: true, schema: [type:'string'] ]],
                    requestBody: [ required: true, content: [ 'application/json': [ schema: [ type:'object', required:['query'], properties: [ query:[type:'string', example:'UPDATE users SET name=? WHERE id=?'], args:[type:'array', example:['Alice', 1]] ] ] ] ] ],
                    responses  : [
                        '200': [ description: 'Result', content: [ 'application/json': [ schema: [ type:'object', properties: [ success:[type:'boolean'], data:[type:'integer'] ] ] ] ] ],
                        '400': [ description: 'Bad SQL or missing params' ],
                        '500': [ description: 'Driver / server error' ]
                    ]
                ]
            ],
            '/eval': [
                post: [
                    summary    : 'Evaluate arbitrary Groovy (db, common, config modules in binding)',
                    operationId: 'eval',
                    requestBody: [ required: true, content: [ 'text/plain': [ schema: [type:'string', example:"db.queryResults('SELECT 1', [:])"] ] ] ],
                    responses  : [
                        '200': [ description: 'Script result', content: [ 'application/json': [ schema: [ type:'object', properties: [ success:[type:'boolean'], output:[type:'string'], result:[description:'Return value of the script'] ] ] ] ] ],
                        '500': [ description: 'Script threw an exception' ]
                    ]
                ]
            ],
            '/reload': [
                get: [
                    summary    : 'Flush module cache — next request recompiles .groovy files from disk',
                    operationId: 'reload',
                    responses  : [
                        '200': [ description: 'Cache cleared', content: [ 'application/json': [ schema: [ type:'object', properties: [ status:[type:'string'], cleared:[type:'array', items:[type:'string']] ] ] ] ] ]
                    ]
                ]
            ],
            '/shutdown': [
                post: [
                    summary    : 'Graceful shutdown',
                    operationId: 'shutdown',
                    responses  : [ '200': [ description: 'Shutting down' ] ]
                ]
            ],
            '/exit': [
                post: [
                    summary    : 'Alias for /shutdown',
                    operationId: 'exit',
                    responses  : [ '200': [ description: 'Shutting down' ] ]
                ]
            ]
        ]
    ]
}

route('/openapi') { HttpExchange ex ->
    lastActivity.set(System.currentTimeMillis())
    respond(ex, 200, JSON.toJson(buildSpec()))
}

// GET /  — RapidDoc UI (unauthenticated). It must NOT embed TOKEN: this page needs no auth, and the token unlocks
// /eval (arbitrary Groovy). To use "try it", paste the token from php/temp/wasql-groovy-server.token into the UI.
route('/') { HttpExchange ex ->
    if (ex.requestURI.path != '/') { respond(ex, 404, wrapErr('Not found')); return }
    lastActivity.set(System.currentTimeMillis())
    def html = """\
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>WaSQL Groovy Server — API Docs</title>
  <script type="module" src="https://unpkg.com/rapidoc/dist/rapidoc-min.js"></script>
  <style>
    html, body { height: 100%; margin: 0; }
    rapi-doc img { max-height: 50px; padding: 8px 12px; }
  </style>
</head>
<body>
<rapi-doc
  spec-url="/openapi"
  heading-text="WaSQL Groovy Server"
  show-info="true"
  allow-try="true"
  allow-search="true"
  persist-auth="true"
  show-curl-before-try="true"
  api-key-name="X-WaSQL-Token"
  api-key-location="header"
  theme="light"
  bg-color="#ffffff"
  text-color="#111827"
  header-color="#0056b3"
  primary-color="#f89723"
  nav-bg-color="#0d1b35"
  nav-text-color="#a0c4ff"
  nav-hover-bg-color="#0086ff"
  nav-hover-text-color="#ffffff"
  nav-accent-color="#f89723"
>
  <img slot="logo" src="https://www.wasql.com/images/wasql_logo.png" />
  <style slot="rapidoc-style">
    input { background-color: #ffffff !important; color: #111827 !important; }
  </style>
</rapi-doc>
</body>
</html>"""
    respondAs(ex, 200, 'text/html; charset=UTF-8', html)
}

// ── Start ─────────────────────────────────────────────────────────────────────
// pid file + shutdown hook were written early (see Initialise). Write the token
// only now, once startup succeeded, so a caller never authenticates against a
// half-initialised server.
// The token unlocks /eval (arbitrary Groovy) and every query, so the file must be readable by its owner only from
// the moment it exists. Files.createTempFile creates it rw------- on Linux/macOS; writing there and then renaming it
// into place also means PHP never reads a half-written (empty) token. On Windows it inherits its folder's ACL.
def tokenTmp = java.nio.file.Files.createTempFile(TOKEN_FILE.absoluteFile.parentFile.toPath(), '.groovy-token-', '.tmp')
try {
    tokenTmp.toFile().text = "${TOKEN}\n"
    try { java.nio.file.Files.move(tokenTmp, TOKEN_FILE.toPath(), java.nio.file.StandardCopyOption.REPLACE_EXISTING, java.nio.file.StandardCopyOption.ATOMIC_MOVE) }
    catch (java.nio.file.AtomicMoveNotSupportedException ignored) { java.nio.file.Files.move(tokenTmp, TOKEN_FILE.toPath(), java.nio.file.StandardCopyOption.REPLACE_EXISTING) }
} finally {
    java.nio.file.Files.deleteIfExists(tokenTmp)
}
TOKEN_FILE.setReadable(false, false); TOKEN_FILE.setWritable(false, false)
TOKEN_FILE.setReadable(true, true);   TOKEN_FILE.setWritable(true, true)
server.start()
log("Listening on 127.0.0.1:${PORT}  PID ${PID}")
log("Token file: ${TOKEN_FILE.path}")
log("Threads: ${THREADS}  Queue: 512  Max body: ${MAX_BODY_MB} MB")
// show the connection caps up front, so a wrong licence-sized number is noticed at startup, not under load
def capLines = DATABASE.findAll { k, v -> v instanceof Map }.collect { String k, Map v -> def c = dbSlotLimits(v); c.db > 0 ? "${k}=${c.db} (per caller ${c.user})" : null }.findAll { it }
log("Connection caps: ${capLines ? capLines.join(', ') : 'none'}")
log("Auto-shutdown: ${IDLE_TIMEOUT_MS > 0 ? "${IDLE_TIMEOUT_MS / 60000 as long} min idle" : 'disabled'}")
log("Stuck-request report: ${STUCK_MS > 0 ? "after ${STUCK_MS / 60000 as long} min" : 'disabled'}")
log("Auto-cancel: ${AUTOCANCEL_GRACE_MS > 0 ? "${AUTOCANCEL_GRACE_MS / 1000 as long}s after the caller's timeout" : 'disabled'}")
log("Log cap: ${LOG_FILE && LOG_MAX_BYTES > 0 ? "${LOG_FILE.path} rolls at ${LOG_MAX_BYTES / 1048576 as long} MB (keeps the newest half)" : 'disabled'}")

// ── Idle watchdog ─────────────────────────────────────────────────────────────
scheduler.scheduleAtFixedRate({
    // each check in its own try so one failing never stops the others
    // Throwable, not Exception: an Error (OutOfMemoryError, StackOverflowError) escaping a scheduleAtFixedRate task
    // silently cancels every later run - stuck reports, auto-cancel and the idle shutdown would stop for good
    try { reportStuckRequests() } catch (Throwable e) { log("Stuck-request check error: ${e}") }
    try { autoCancelAbandoned() } catch (Throwable e) { log("Auto-cancel check error: ${e}") }
    try { trimLogIfNeeded() }    catch (Throwable e) { log("Log trim error: ${e}") }
    try { pruneUserSlots() }     catch (Throwable e) { log("Slot prune error: ${e}") }
    try {
        if (IDLE_TIMEOUT_MS > 0) {
            long idleMs = System.currentTimeMillis() - lastActivity.get()
            // never shut down under a running query - System.exit would kill it mid-fetch and the caller gets
            // an empty reply. Monitoring calls (/status, /stats...) are not work and do not hold the server up.
            boolean working = INFLIGHT.values().any { it.ctx in WORK_ENDPOINTS }
            if (idleMs >= IDLE_TIMEOUT_MS && !working) {
                log("Idle for ${idleMs / 60000 as long} min - shutting down")
                doShutdown('idle timeout')
            }
        }
    } catch (Throwable e) {
        log("Watchdog error: ${e}")
    }
}, 60, 60, TimeUnit.SECONDS)
