/**
config.groovy parses config.xml and builds CONFIG and ALLCONFIG maps

References:
    https://groovy-lang.org/processing-xml.html

Installation:
    Groovy includes XmlSlurper by default - no additional dependencies needed
*/

//---------- begin function newXmlSlurper
/**
* @describe creates an XmlSlurper instance, resolving the class reflectively so the script runs on any Groovy version (groovy.util through 3.x, groovy.xml in 4+)
* @return object
* @usage
*	xml = newXmlSlurper().parseText(xmlText)
*/
def newXmlSlurper = {
    def cls
    try { cls = Class.forName('groovy.xml.XmlSlurper') }          // Groovy 4+
    catch (ClassNotFoundException ignored) { cls = Class.forName('groovy.util.XmlSlurper') } // Groovy 2.x/3.x
    cls.getDeclaredConstructor().newInstance()
}

// Get paths - try multiple methods for cross-platform compatibility
def scriptDir = null
def parentPath = null
def configFile = null
def attemptedPaths = []

try {
    // Method 1: Using codeSource location
    scriptDir = new File(getClass().protectionDomain.codeSource.location.path).parent
    parentPath = new File(scriptDir).parentFile.absolutePath
    configFile = "${parentPath}${File.separator}config.xml"
    attemptedPaths << new File(configFile).absolutePath

    // Check if config exists, if not try other methods
    if (!new File(configFile).exists()) {
        throw new Exception("Config not found at ${configFile}")
    }
} catch (Exception e1) {
    try {
        // Method 2: Using URI to handle URL encoding properly
        def thisFile = new File(getClass().protectionDomain.codeSource.location.toURI())
        scriptDir = thisFile.isFile() ? thisFile.parentFile.absolutePath : thisFile.absolutePath
        parentPath = new File(scriptDir).parentFile.absolutePath
        configFile = "${parentPath}${File.separator}config.xml"
        attemptedPaths << new File(configFile).absolutePath

        if (!new File(configFile).exists()) {
            throw new Exception("Config not found at ${configFile}")
        }
    } catch (Exception e2) {
        // Method 3: Try current directory's parent
        scriptDir = new File('.').absolutePath
        parentPath = new File(scriptDir).parentFile.absolutePath
        configFile = "${parentPath}${File.separator}config.xml"
        attemptedPaths << new File(configFile).absolutePath

        if (!new File(configFile).exists()) {
            // Method 4: Try ../config.xml relative
            configFile = "../config.xml"
            attemptedPaths << new File(configFile).absolutePath
        }
    }
}

// HTTP_HOST - default to localhost for command line stuff
// Remove 'def' to make these script binding variables accessible to other scripts
HTTP_HOST = System.getenv('HTTP_HOST') ?: 'localhost'

// ALLCONFIG
ALLCONFIG = [:]
try {
    def xmlFile = new File(configFile)
    if (xmlFile.exists()) {
        // CLI only: inside the Groovy server this went to its log, without the timestamp prefix, on every start and /reload
        if (!binding.hasVariable('wasqlTrackConnection')) System.err.println("Found config.xml at: ${xmlFile.absolutePath}")
        def xmlText = xmlFile.text
        def xml = newXmlSlurper().parseText(xmlText)

        // Convert XML to Map recursively
        ALLCONFIG = xmlToMap(xml)
    } else {
        System.err.println("Config file not found!")
        System.err.println("Searched in the following locations:")
        attemptedPaths.eachWithIndex { path, idx ->
            System.err.println("  ${idx + 1}. ${path}")
        }
        System.err.println("\nCurrent working directory: ${new File('.').absolutePath}")
        System.err.println("Script location: ${getClass().protectionDomain.codeSource.location}")
    }
} catch (Exception e) {
    System.err.println("Error parsing config.xml: ${e.message}")
    e.printStackTrace()
    System.err.println("\nSearched in the following locations:")
    attemptedPaths.eachWithIndex { path, idx ->
        System.err.println("  ${idx + 1}. ${path}")
    }
}

// DATABASE
DATABASE = [:]
if (ALLCONFIG.database) {
    def dbList = ALLCONFIG.database
    if (dbList instanceof Map) {
        // Single database
        def db = dbList
        if (db.name) {
            DATABASE[db.name] = db
        }
    } else if (dbList instanceof List) {
        // Multiple databases
        dbList.each { db ->
            if (db instanceof Map && db.name) {
                DATABASE[db.name] = db
            }
        }
    }
}

// CONFIG
CONFIG = [:]
if (ALLCONFIG.host) {
    def hostList = ALLCONFIG.host
    def hosts = hostList instanceof List ? hostList : [hostList]

    hosts.each { chost ->
        if (chost instanceof Map && chost.name == HTTP_HOST) {
            // Load allhost keys first
            if (ALLCONFIG.allhost) {
                ALLCONFIG.allhost.each { k, v ->
                    CONFIG[k] = v
                }
            }

            // Check for sameas
            if (chost.sameas) {
                hosts.each { shost ->
                    if (shost.name == chost.sameas) {
                        shost.each { k, v ->
                            CONFIG[k] = v
                        }
                    }
                }
            }

            // Load the host keys (override)
            chost.each { k, v ->
                CONFIG[k] = v
            }
        }
    }
}

//---------- begin function xmlToMap
/**
* @describe recursively converts an XML GPathResult node to a map (or a string for a pure text leaf)
* @param params node object
* @return mixed
* @usage
*	ALLCONFIG = xmlToMap(xml)
*/
def xmlToMap(node) {
    def map = [:]

    if (node.children().size() == 0 && node.attributes().size() == 0) {
        // Pure text leaf node - return text value
        return node.text()
    }

    // Get attributes
    node.attributes().each { k, v ->
        map[k.toString()] = v
    }

    // Group children by name
    def childGroups = node.children().groupBy { it.name() }

    childGroups.each { name, children ->
        if (children.size() == 1) {
            // Single child
            def child = children[0]
            if (child.children().size() == 0 && child.attributes().size() == 0) {
                // Simple text node
                map[name] = child.text()
            } else {
                // Complex node
                map[name] = xmlToMap(child)
            }
        } else {
            // Multiple children with same name - create list
            map[name] = children.collect { xmlToMap(it) }
        }
    }

    return map
}

//---------- begin function value
/**
* @describe returns a specific key value from CONFIG, or the whole CONFIG map when no key is passed
* @param params k string
* @return mixed
* @usage
*	v = config.value('name')
*	c = config.value()
*/
def value(k = '') {
    if (k && CONFIG.containsKey(k)) {
        return CONFIG[k]
    }
    return CONFIG
}

//---------- begin function database
/**
* @describe returns a database entry (or sub-key) from the DATABASE map, or the whole map when no key is passed
* @param params k string, sk string
*	k: database name
*	sk: sub-key within that database entry (optional)
* @return mixed
* @usage
*	v = config.database('name')
*	c = config.database()
*	v = config.database('dbname', 'dbuser')
*/
def database(k = '', sk = '') {
    if (k && DATABASE.containsKey(k)) {
        if (sk && DATABASE[k] instanceof Map && DATABASE[k].containsKey(sk)) {
            return DATABASE[k][sk]
        }
        return DATABASE[k]
    }
    return DATABASE
}

// Export for use as module
return this
