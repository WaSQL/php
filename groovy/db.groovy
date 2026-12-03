/**
db.groovy - Database abstraction layer for WaSQL Groovy
Routes database operations to appropriate database-specific drivers

References:
    Dynamically loads database drivers based on dbtype from config.xml
*/

import groovy.sql.Sql
import groovy.transform.Field

// Use WASQL variables passed from PHP (if available)
// Otherwise try to load config module for standalone usage
// @Field makes these accessible to functions in this script
@Field DATABASE = null
@Field CONFIG = null
@Field common = null
// compiled driver modules, see loadModule
@Field MODULE_CACHE = new java.util.concurrent.ConcurrentHashMap<String, Map>()

try {
    // First try to use PHP-provided variables (when running embedded)
    // These are set in the main script by common.php's evalGroovyCode function
    DATABASE = WASQL_DATABASE
    CONFIG = WASQL_CONFIG
} catch (MissingPropertyException e) {
    // Not running embedded, WASQL variables not available - will load modules below
} catch (Exception e) {
    // Other error - will load modules below
}

// If not available, load config module (standalone mode)
if (DATABASE == null || CONFIG == null) {
    def attemptedConfigPaths = []

    try {
        // Try multiple methods to find config.groovy
        def configScript = null

        // Method 0: Check environment variable
        def configPath = System.getenv('WASQL_CONFIG_PATH')
        if (configPath) {
            def envPath = new File(configPath, 'config.groovy')
            attemptedConfigPaths << envPath.absolutePath
            configScript = envPath
            if (!configScript.exists()) {
                configScript = null
            }
        }

        // Method 1: Try using script location
        if (configScript == null || !configScript.exists()) {
            try {
                def scriptDir = new File(getClass().protectionDomain.codeSource.location.path).parent
                def method1Path = new File(scriptDir, 'config.groovy')
                attemptedConfigPaths << method1Path.absolutePath
                configScript = method1Path
                if (!configScript.exists()) {
                    configScript = null
                }
            } catch (Exception e1) {
                attemptedConfigPaths << "Method 1 failed: ${e1.message}"
            }
        }

        // Method 2: Try current directory
        if (configScript == null || !configScript.exists()) {
            def method2Path = new File('config.groovy')
            attemptedConfigPaths << method2Path.absolutePath
            configScript = method2Path
            if (!configScript.exists()) {
                configScript = null
            }
        }

        // Method 3: Try script's directory using different approach
        if (configScript == null || !configScript.exists()) {
            try {
                def thisFile = new File(getClass().protectionDomain.codeSource.location.toURI())
                def method3Path = thisFile.isFile() ? new File(thisFile.parentFile, 'config.groovy') : new File(thisFile, 'config.groovy')
                attemptedConfigPaths << method3Path.absolutePath
                configScript = method3Path
                if (!configScript.exists()) {
                    configScript = null
                }
            } catch (Exception e3) {
                attemptedConfigPaths << "Method 3 failed: ${e3.message}"
            }
        }

        if (configScript != null && configScript.exists()) {
            def configModule = new GroovyShell(this.binding).evaluate(configScript)
            if (DATABASE == null) DATABASE = configModule.DATABASE
            if (CONFIG == null) CONFIG = configModule.CONFIG
        } else {
            dbWarn("[db.groovy] ERROR: Could not find config.groovy!")
            dbWarn("[db.groovy] Searched in the following locations:")
            attemptedConfigPaths.eachWithIndex { path, idx ->
                dbWarn("  ${idx + 1}. ${path}")
            }
            dbWarn("[db.groovy] Current working directory: ${new File('.').absolutePath}")
            dbWarn("[db.groovy] Hint: Set WASQL_CONFIG_PATH environment variable to the directory containing config.groovy")
            DATABASE = [:]
            CONFIG = [:]
        }
    } catch (Exception e) {
        dbWarn("[db.groovy] ERROR loading config module: ${e.message}")
        e.printStackTrace()
        dbWarn("[db.groovy] Searched in the following locations:")
        attemptedConfigPaths.eachWithIndex { path, idx ->
            dbWarn("  ${idx + 1}. ${path}")
        }
        DATABASE = [:]
        CONFIG = [:]
    }
}

// Load common module for error handling
try {
    def commonScript = new File(new File(getClass().protectionDomain.codeSource.location.path).parent, 'common.groovy')
    common = new GroovyShell(this.binding).parse(commonScript)
} catch (Exception e) {
    // Define minimal error handling if common not available
    common = [
        debug: { Exception err -> "Error: ${err.message}" },
        // inside the Groovy server, rethrow: System.exit would kill the daemon for every user (same rule as common.abort)
        abort: { Exception err -> if (binding.hasVariable('wasqlTrackConnection')) throw err; System.err.println("Error: ${err.message}"); System.exit(1) }
    ]
}

//---------- begin function dbWarn
/**
* @describe reports a db.groovy problem on STDERR - never stdout, which is the script's real output from the CLI (a
*	message there could corrupt results the caller parses). Inside the Groovy server it gets the server log's prefix
* @param params msg string
* @return void
* @usage
*	dbWarn("[db.groovy] ERROR: config.xml not found")
*/
def dbWarn(Object msg) {
    if (binding.hasVariable('wasqlTrackConnection')) System.err.println("[wasql-groovy] ${new Date().format('HH:mm:ss')} db.groovy: ${msg}")
    else System.err.println(msg)
}

//---------- begin function queryResults
/**
* @describe runs a SELECT query, routing to the driver for the database's dbtype
* @param params dbname string, query string, params map
*	dbname: database name from a database tag in config.xml
*	params: connection/driver parameters to override
* @return list
* @usage
*	recs = db.queryResults('dbtest', 'select * from states')
*/
def queryResults(String dbname, String query, Map params = [:]) {
    // Ensure DATABASE is loaded
    ensureDatabaseLoaded()

    // Ensure params is not null (can happen with trailing commas on some platforms)
    if (params == null) {
        params = [:]
    }

    if (!DATABASE.containsKey(dbname)) {
        def available = DATABASE.keySet().size() > 0 ? DATABASE.keySet().join(', ') : 'none'
        dbWarn("[queryResults] ERROR: Database '${dbname}' not found. Available: ${available}")
        return "Database '${dbname}' not found in config.xml. Available databases: ${available}"
    }

    def dbtype = DATABASE[dbname].dbtype?.toLowerCase()

    // Add DATABASE settings to params
    DATABASE[dbname].each { k, v ->
        params[k] = v
    }

    try {
        // Route to appropriate database driver
        if (dbtype?.startsWith('hana')) {
            def hanadb = loadModule('hanadb')
            return hanadb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('mssql')) {
            def mssqldb = loadModule('mssqldb')
            return mssqldb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('mysql')) {
            def mysqldb = loadModule('mysqldb')
            return mysqldb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('oracle')) {
            def oracledb = loadModule('oracledb')
            return oracledb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('snowflake')) {
            def snowflakedb = loadModule('snowflakedb')
            return snowflakedb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('sqlite')) {
            def sqlitedb = loadModule('sqlitedb')
            return sqlitedb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('ctree')) {
            def ctreedb = loadModule('ctreedb')
            return ctreedb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('postgre')) {
            def postgresdb = loadModule('postgresdb')
            return postgresdb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('msaccess')) {
            def msaccessdb = loadModule('msaccessdb')
            return msaccessdb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('mscsv')) {
            def mscsvdb = loadModule('mscsvdb')
            return mscsvdb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('msexcel')) {
            def msexceldb = loadModule('msexceldb')
            return msexceldb.queryResults(query, params)
        }
        else if (dbtype?.startsWith('firebird')) {
            def firebirddb = loadModule('firebirddb')
            return firebirddb.queryResults(query, params)
        }
        else {
            return "Unsupported database type: ${dbtype}"
        }
    } catch (Exception err) {
        throw err
    }
}

//---------- begin function executeSQL
/**
* @describe executes a non-SELECT SQL statement (INSERT/UPDATE/DELETE/DDL), routing to the driver for the database's dbtype
* @param params dbname string, query string, params map
*	dbname: database name from a database tag in config.xml
*	params: connection/driver parameters to override
* @return boolean
*	true on success, or an error message string on failure
* @usage
*	ok = db.executeSQL('dbtest', 'INSERT INTO users...')
*/
def executeSQL(String dbname, String query, Map params = [:]) {
    // Ensure DATABASE is loaded
    ensureDatabaseLoaded()

    if (params == null) {
        params = [:]
    }

    if (!DATABASE.containsKey(dbname)) {
        def available = DATABASE.keySet().size() > 0 ? DATABASE.keySet().join(', ') : 'none'
        return "Database '${dbname}' not found in config.xml. Available databases: ${available}"
    }

    def dbtype = DATABASE[dbname].dbtype?.toLowerCase()

    // Add DATABASE settings to params
    DATABASE[dbname].each { k, v ->
        params[k] = v
    }

    try {
        // Route to appropriate database driver
        if (dbtype?.startsWith('hana')) {
            def hanadb = loadModule('hanadb')
            return hanadb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('mssql')) {
            def mssqldb = loadModule('mssqldb')
            return mssqldb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('mysql')) {
            def mysqldb = loadModule('mysqldb')
            return mysqldb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('oracle')) {
            def oracledb = loadModule('oracledb')
            return oracledb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('snowflake')) {
            def snowflakedb = loadModule('snowflakedb')
            return snowflakedb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('sqlite')) {
            def sqlitedb = loadModule('sqlitedb')
            return sqlitedb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('ctree')) {
            def ctreedb = loadModule('ctreedb')
            return ctreedb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('postgre')) {
            def postgresdb = loadModule('postgresdb')
            return postgresdb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('msaccess')) {
            def msaccessdb = loadModule('msaccessdb')
            return msaccessdb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('mscsv')) {
            def mscsvdb = loadModule('mscsvdb')
            return mscsvdb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('msexcel')) {
            def msexceldb = loadModule('msexceldb')
            return msexceldb.executeSQL(query, params)
        }
        else if (dbtype?.startsWith('firebird')) {
            def firebirddb = loadModule('firebirddb')
            return firebirddb.executeSQL(query, params)
        }
        else {
            return "Unsupported database type: ${dbtype}"
        }
    } catch (Exception err) {
        throw err
    }
}

//---------- begin function executePS
/**
* @describe executes a prepared statement with parameters, routing to the driver for the database's dbtype
* @param params dbname string, query string, args map, params map
*	dbname: database name from a database tag in config.xml
*	args: query arguments
*	params: connection/driver parameters to override
* @return boolean
*	true on success, or an error message string on failure
* @usage
*	ok = db.executePS('dbtest', 'INSERT INTO users VALUES (?, ?)', [name: 'John', email: 'john@example.com'])
*/
def executePS(String dbname, String query, Map args = [:], Map params = [:]) {
    // Ensure DATABASE is loaded
    ensureDatabaseLoaded()

    if (params == null) {
        params = [:]
    }
    if (args == null) {
        args = [:]
    }

    if (!DATABASE.containsKey(dbname)) {
        def available = DATABASE.keySet().size() > 0 ? DATABASE.keySet().join(', ') : 'none'
        return "Database '${dbname}' not found in config.xml. Available databases: ${available}"
    }

    def dbtype = DATABASE[dbname].dbtype?.toLowerCase()

    // Add DATABASE settings to params
    DATABASE[dbname].each { k, v ->
        params[k] = v
    }

    try {
        // Route to appropriate database driver
        if (dbtype?.startsWith('hana')) {
            def hanadb = loadModule('hanadb')
            return hanadb.executePS(query, args, params)
        }
        else if (dbtype?.startsWith('mssql')) {
            def mssqldb = loadModule('mssqldb')
            return mssqldb.executePS(query, args, params)
        }
        else if (dbtype?.startsWith('mysql')) {
            def mysqldb = loadModule('mysqldb')
            return mysqldb.executePS(query, args, params)
        }
        else if (dbtype?.startsWith('oracle')) {
            def oracledb = loadModule('oracledb')
            return oracledb.executePS(query, args, params)
        }
        else if (dbtype?.startsWith('snowflake')) {
            def snowflakedb = loadModule('snowflakedb')
            return snowflakedb.executePS(query, args, params)
        }
        else if (dbtype?.startsWith('sqlite')) {
            def sqlitedb = loadModule('sqlitedb')
            return sqlitedb.executePS(query, args, params)
        }
        else if (dbtype?.startsWith('ctree')) {
            def ctreedb = loadModule('ctreedb')
            return ctreedb.executePS(query, args, params)
        }
        else if (dbtype?.startsWith('postgre')) {
            def postgresdb = loadModule('postgresdb')
            return postgresdb.executePS(query, args, params)
        }
        else if (dbtype?.startsWith('msaccess')) {
            def msaccessdb = loadModule('msaccessdb')
            return msaccessdb.executePS(query, args, params)
        }
        else if (dbtype?.startsWith('firebird')) {
            def firebirddb = loadModule('firebirddb')
            return firebirddb.executePS(query, args, params)
        }
        else {
            return "Unsupported database type: ${dbtype}"
        }
    } catch (Exception err) {
        throw err
    }
}

//---------- begin function connect
/**
* @describe returns a database connection, routing to the driver for the database's dbtype
* @param params dbname string, params map
*	dbname: database name from a database tag in config.xml
*	params: connection/driver parameters to override
* @return object
*	Sql connection object, or null if the database is unknown or unsupported
* @usage
*	sql = db.connect('dbtest')
*/
def connect(String dbname, Map params = [:]) {
    // Ensure DATABASE is loaded
    ensureDatabaseLoaded()

    if (params == null) {
        params = [:]
    }

    if (!DATABASE.containsKey(dbname)) {
        return null
    }

    def dbtype = DATABASE[dbname].dbtype?.toLowerCase()

    // Add DATABASE settings to params
    DATABASE[dbname].each { k, v ->
        params[k] = v
    }

    try {
        // Route to appropriate database driver
        if (dbtype?.startsWith('hana')) {
            def hanadb = loadModule('hanadb')
            return hanadb.connect(params)
        }
        else if (dbtype?.startsWith('mssql')) {
            def mssqldb = loadModule('mssqldb')
            return mssqldb.connect(params)
        }
        else if (dbtype?.startsWith('mysql')) {
            def mysqldb = loadModule('mysqldb')
            return mysqldb.connect(params)
        }
        else if (dbtype?.startsWith('oracle')) {
            def oracledb = loadModule('oracledb')
            return oracledb.connect(params)
        }
        else if (dbtype?.startsWith('snowflake')) {
            def snowflakedb = loadModule('snowflakedb')
            return snowflakedb.connect(params)
        }
        else if (dbtype?.startsWith('sqlite')) {
            def sqlitedb = loadModule('sqlitedb')
            return sqlitedb.connect(params)
        }
        else if (dbtype?.startsWith('ctree')) {
            def ctreedb = loadModule('ctreedb')
            return ctreedb.connect(params)
        }
        else if (dbtype?.startsWith('postgre')) {
            def postgresdb = loadModule('postgresdb')
            return postgresdb.connect(params)
        }
        else if (dbtype?.startsWith('msaccess')) {
            def msaccessdb = loadModule('msaccessdb')
            return msaccessdb.connect(params)
        }
        else if (dbtype?.startsWith('mscsv')) {
            def mscsvdb = loadModule('mscsvdb')
            return mscsvdb.connect(params)
        }
        else if (dbtype?.startsWith('msexcel')) {
            def msexceldb = loadModule('msexceldb')
            return msexceldb.connect(params)
        }
        else if (dbtype?.startsWith('firebird')) {
            def firebirddb = loadModule('firebirddb')
            return firebirddb.connect(params)
        }
        else {
            return null
        }
    } catch (Exception err) {
        common.abort(err)
        return null
    }
}

//---------- begin function ensureDatabaseLoaded
/**
* @describe lazily loads the DATABASE map from config.xml if it has not been populated yet
* @return void
* @usage
*	ensureDatabaseLoaded()
*/
private def ensureDatabaseLoaded() {
    if (DATABASE != null && DATABASE.size() > 0) {
        return // Already loaded
    }

    try {
        def configXml = null

        // Try to find config.xml: first the install this script belongs to (groovy/..), so a box hosting both
        // /var/www/wasql and /var/www/wasql_stage never reads the other install's config
        def locations = [
            new File(new File(getClass().protectionDomain.codeSource.location.path).parentFile.parentFile, 'config.xml'),
            new File('../config.xml'),
            new File('config.xml'),
            new File('/var/www/wasql_stage/config.xml'),
            new File('/var/www/wasql/config.xml')
        ]

        for (def loc : locations) {
            if (loc.exists()) {
                configXml = loc
                break
            }
        }

        if (configXml != null && configXml.exists()) {
            // Try to load XmlSlurper dynamically to avoid compile-time dependency
            // Try both groovy.xml (2.x+) and groovy.util (1.x) packages
            def xmlSlurperClass = null
            try {
                xmlSlurperClass = Class.forName('groovy.xml.XmlSlurper')
            } catch (ClassNotFoundException e1) {
                try {
                    // Try older package location for Groovy 1.x
                    xmlSlurperClass = Class.forName('groovy.util.XmlSlurper')
                } catch (ClassNotFoundException e2) {
                    dbWarn("=" * 70)
                    dbWarn("ERROR: Groovy XML support not available!")
                    dbWarn("=" * 70)
                    dbWarn("The XmlSlurper class is required but not found.")
                    dbWarn("Tried: groovy.xml.XmlSlurper (Groovy 2.x+)")
                    dbWarn("       groovy.util.XmlSlurper (Groovy 1.x)")
                    dbWarn("To fix this on Ubuntu/Debian:")
                    dbWarn("  sudo apt-get install groovy-all")
                    dbWarn("Or download groovy-all.jar from:")
                    dbWarn("  https://repo1.maven.org/maven2/org/codehaus/groovy/groovy-all/")
                    dbWarn("  And add to: /usr/share/groovy/lib/")
                    dbWarn("Current Groovy version: ${GroovySystem.version}")
                    dbWarn("Groovy home: ${System.getenv('GROOVY_HOME') ?: 'not set'}")
                    dbWarn("=" * 70)
                    DATABASE = [:]
                    CONFIG = [:]
                    return
                }
            }

            // Parse XML using dynamically loaded class
            def parser = xmlSlurperClass.newInstance()
            def xml = parser.parse(configXml)

            DATABASE = [:]
            xml.database.each { db ->
                def dbMap = [:]
                // Get all attributes from the database element
                db.attributes().each { key, value ->
                    dbMap[key] = value
                }
                if (dbMap.name) {
                    DATABASE[dbMap.name] = dbMap
                }
            }
        } else {
            dbWarn("[db.groovy] ERROR: config.xml not found. Tried locations:")
            locations.each { dbWarn("  - ${it.absolutePath}") }
            DATABASE = [:]
            CONFIG = [:]
        }
    } catch (Exception e) {
        dbWarn("[db.groovy] ERROR loading config: ${e.message}")
        e.printStackTrace()
        DATABASE = [:]
        CONFIG = [:]
    }
}

//---------- begin function convertStr
/**
* @describe converts an object to its string representation (helper for JSON serialization)
* @param params o mixed
* @return string
* @usage
*	db.convertStr(o)
*/
def convertStr(Object o) {
    if (o == null) return null
    return o.toString()
}

//---------- begin function loadModule
/**
* @describe dynamically parses a database driver module from the script directory
* @param params moduleName string
*	moduleName: module file name without the .groovy extension
* @return object
* @usage
*	def mysqldb = loadModule('mysqldb')
*/
private def loadModule(String moduleName) {
    def moduleFile = new File(new File(getClass().protectionDomain.codeSource.location.path).parent, "${moduleName}.groovy")
    if (!moduleFile.exists()) {
        throw new FileNotFoundException("Module not found: ${moduleName}.groovy")
    }
    // Compile once and reuse: parsing on every call recompiled the driver for each query (slow, and every compile
    // leaves a fresh classloader and its classes in metaspace). The entry is rebuilt if the file changes on disk.
    long stamp = moduleFile.lastModified()
    def cached = MODULE_CACHE.get(moduleName)
    if (cached != null && cached.stamp == stamp) return cached.script
    // Hand the driver the Groovy server's hooks (wasqlTrackConnection / wasqlCancelled / wasqlOpenSql) when db itself was
    // loaded by the server. With an empty binding, queries run through db (e.g. from /eval) were untracked, could
    // not be cancelled and skipped pooling. A fresh Binding, so driver and db variables never collide; the CLI has none.
    def driverBinding = new Binding()
    ['wasqlTrackConnection', 'wasqlCancelled', 'wasqlOpenSql'].each { v ->
        if (binding.hasVariable(v)) driverBinding.setVariable(v, binding.getVariable(v))
    }
    def script = new GroovyShell(driverBinding).parse(moduleFile)
    MODULE_CACHE.put(moduleName, [stamp: stamp, script: script])
    return script
}

// Export for use as module
return this
