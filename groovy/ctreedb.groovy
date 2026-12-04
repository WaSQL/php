/**
Installation
	FairCom c-treeACE JDBC driver can be downloaded from:
	https://www.faircom.com/products/faircom-db

	Required JAR files (should be in lib folder):
		- ctreeJDBC.jar

	For standalone usage, place ctreeJDBC.jar in the classpath

References
	https://docs.faircom.com/doc/ctreeACE/JDBC_Developer_Guide.pdf
	https://www.faircom.com/products/faircom-db
*/

import groovy.sql.Sql
import java.sql.SQLException
import groovy.json.JsonOutput
import groovy.json.JsonGenerator


//---------- begin function preflightTcp
/**
* @describe opens (and immediately closes) a TCP socket to host:port so a network problem is reported
*	clearly and quickly, instead of as a JDBC login that hangs
* @param host string, port int, timeoutMs int
* @return null if reachable, otherwise a message that says what is wrong and how to fix it
* @usage err = preflightTcp('dbhost', 6597, 5000)
*/
def preflightTcp(String host, int port, int timeoutMs) {
	def sock = new java.net.Socket()
	try {
		sock.connect(new java.net.InetSocketAddress(host, port), timeoutMs)
		return null
	} catch (java.net.UnknownHostException e) {
		return "Cannot resolve host '${host}'. Fix: check dbhost spelling in config.xml, DNS, or connect the VPN."
	} catch (java.net.SocketTimeoutException e) {
		return "No response from ${host}:${port} after ${timeoutMs / 1000}s - packets are being dropped. Fix: connect the VPN, open the firewall for port ${port}, or confirm the c-treeACE server is up."
	} catch (java.net.ConnectException e) {
		return "${host}:${port} refused the connection (${e.message}). Fix: the c-treeACE service is not running or dbport is wrong in config.xml."
	} catch (Exception e) {
		return "Cannot connect to ${host}:${port}: ${e.message}"
	} finally {
		try { sock.close() } catch (Exception ignore) {}
	}
}

//---------- begin function connect
/**
* @describe creates and returns a database connection to FairCom c-treeACE
* @param params params map
*	dbhost: c-treeACE server hostname or IP (default: localhost)
*	dbport: c-treeACE server port (default: 6597)
*	dbuser: database username
*	dbpass: database password
*	dbname: database name (optional)
*	connect: full JDBC URL if provided (overrides other params)
* @return object
*	connection object
* @usage
*	sql = ctreedb.connect(params)
*/
def connect(Map params) {
	def dbuser = params.dbuser ?: ''
	def dbpass = params.dbpass ?: ''

	try {
		def url

		// Check if custom connect string is provided
		if (params.connect) {
			def connectStr = params.connect

			// Check if it's an ODBC-style connection string (contains semicolons and key=value pairs)
			if (connectStr.contains(';') && connectStr.contains('=')) {
				// Parse ODBC connection string: DRIVER={...};Server=...;Port=...;Database=...
				def odbcParams = [:]
				connectStr.split(';').each { param ->
					def parts = param.split('=', 2)
					if (parts.size() == 2) {
						def key = parts[0].trim().toLowerCase()
						def value = parts[1].trim().replaceAll(/^\{|\}$/, '') // Remove curly braces
						odbcParams[key] = value
					}
				}

				// Build JDBC URL from ODBC parameters.
				// A DSN-style string (DSN=...;UID=...;PWD=...) carries no Server/Port/Database,
				// so fall back to the explicit dbhost/dbport/dbname params when absent — otherwise
				// the URL degrades to jdbc:ctree://localhost:6597 with no database, which the
				// driver rejects with acceptsURL()==false ("No suitable driver found").
				def server = odbcParams['server'] ?: odbcParams['host'] ?: params.dbhost ?: 'localhost'
				def port = odbcParams['port'] ?: params.dbport ?: '6597'
				def database = odbcParams['database'] ?: odbcParams['db'] ?: params.dbname ?: ''

				// Extract credentials from ODBC UID/PWD keys if not already set
				if (!dbuser) dbuser = odbcParams['uid'] ?: odbcParams['user'] ?: ''
				if (!dbpass) dbpass = odbcParams['pwd'] ?: odbcParams['password'] ?: ''

				url = "jdbc:ctree://${server}:${port}"
				if (database) {
					url += "/${database}"
				}
			}
			// Otherwise assume it's a JDBC URL
			else if (connectStr.startsWith('jdbc:ctree://')) {
				url = connectStr
			}
			// Assume it's just the host part
			else {
				url = "jdbc:ctree://${connectStr}:6597"
			}
		} else {
			// Build c-treeACE JDBC URL from parameters
			def dbhost = params.dbhost ?: 'localhost'
			def dbport = params.dbport ?: '6597'
			def dbname = params.dbname ?: ''

			url = "jdbc:ctree://${dbhost}:${dbport}"
			if (dbname) {
				url += "/${dbname}"
			}
		}

		def driver = 'ctree.jdbc.ctreeDriver'

		// Fail fast with a useful message instead of letting the JDBC login hang for minutes.
		// 1) is the driver jar loadable?  2) can we reach host:port?  3) cap the login wait.
		try { Class.forName(driver) } catch (ClassNotFoundException cnf) {
			throw new SQLException("c-treeACE JDBC driver ${driver} not found. Fix: place ctreeJDBC.jar in the groovy/lib folder and restart the Groovy server (/reload).")
		}
		def hm = (url =~ /^jdbc:ctree:\/\/([^:\/]+):?(\d*)/)
		if (hm.find()) {
			def tcpErr = preflightTcp(hm.group(1), hm.group(2) ? hm.group(2) as int : 6597, 5000)
			if (tcpErr) { throw new SQLException(tcpErr) }
		}

		// Pass charset as a connection property so multi-byte characters
		// (Japanese, Korean, etc.) are not corrupted to '?' by the driver.
		// Use params.charset to override if needed (default: UTF-8).
		def props = new java.util.Properties()
		props.setProperty('user', dbuser)
		props.setProperty('password', dbpass)
		props.setProperty('charSet', params.charset ?: 'UTF-8')

		// The login timeout is JVM-global (DriverManager) and other drivers read it as their default, so it used to cap
		// EVERY database's login at 15s from the first c-tree call on. Apply it for this login only and put the old value
		// back; the lock keeps two overlapping c-tree logins from restoring each other's value.
		def sql
		synchronized (java.sql.DriverManager) {
			int previousTimeout = java.sql.DriverManager.getLoginTimeout()
			java.sql.DriverManager.setLoginTimeout(15)
			try {
				sql = binding.hasVariable('wasqlOpenSql') ? binding.getVariable('wasqlOpenSql').call(url, props, driver, params) : Sql.newInstance(url, props, driver)
			} finally {
				java.sql.DriverManager.setLoginTimeout(previousTimeout)
			}
		}

		// Groovy server only: register the connection so Groovy Manager can cancel this request (no-op from the CLI)
		if (binding.hasVariable('wasqlTrackConnection')) { binding.getVariable('wasqlTrackConnection').call(sql.connection) }
		return sql
	} catch (Exception err) {
		throw err
	}
}

//---------- begin function executeSQL
/**
* @describe executes a SQL query (INSERT, UPDATE, DELETE, etc.)
* @param params query string, params map
* @return boolean
*	true on success, error message string on failure
* @usage
*	ok = ctreedb.executeSQL(query, params)
*/
def executeSQL(String query, Map params = [:]) {
	def sql = null
	try {
		// Connect
		sql = connect(params)

		// Execute the query
		sql.execute(query)
		if (!sql.connection.autoCommit) sql.commit()   // commit() throws on an autocommit connection (MySQL, PostgreSQL, Oracle, SQLite)
		return true

	} catch (Exception err) {
		throw err
	} finally {
		if (sql != null) {
			sql.close()
		}
	}
}

//---------- begin function executePS
/**
* @describe executes a prepared statement with parameters
* @param params query string, args list, params map
* @return boolean
*	true on success, error message string on failure
* @usage
*	query = "INSERT INTO users (name, email) VALUES (?, ?)"
*	ok = ctreedb.executePS(query, ['John Doe', 'john@example.com'], params)
*/
def executePS(String query, List args, Map params = [:]) {
	def sql = null
	try {
		// Connect
		sql = connect(params)

		// Execute the prepared statement
		sql.executeUpdate(query, args)
		if (!sql.connection.autoCommit) sql.commit()   // commit() throws on an autocommit connection (MySQL, PostgreSQL, Oracle, SQLite)
		return true

	} catch (Exception err) {
		throw err
	} finally {
		if (sql != null) {
			sql.close()
		}
	}
}

//---------- begin function queryResults
/**
* @describe executes a query and returns list of records as maps
* @param params query string, params map
*	filename: if provided, writes results to CSV file instead of returning list
*	format: 'json' (default) or 'list' for native Groovy list format
*	skiperrors: if true, skips problematic rows and continues processing (default: false)
*	fetchsize: number of rows to fetch at once from database (default: 1000, 0 for driver default)
*	batchsize: number of rows to buffer before writing to file (default: 100)
*	maxerrors: max consecutive errors before aborting (default: 100, only applies when skiperrors=true)
*	notrim: if true, skips trimming whitespace from values (faster, default: false)
*	querytimeout: seconds the JDBC driver will let the statement run (default: 600, 0 for no limit)
* @return mixed
*	JSON string (default), List of Maps if format='list', filename string if filename provided, or error message on failure
* @usage
*	json = ctreedb.queryResults(query, params)
*	recs = ctreedb.queryResults(query, params + [format: 'list'])
*	csv = ctreedb.queryResults(query, params + [filename: 'output.csv', skiperrors: true, fetchsize: 5000, batchsize: 500])
*	slow = ctreedb.queryResults(query, params + [querytimeout: 3600])
*/
def queryResults(String query, Map params = [:]) {
	// Ensure stdout uses UTF-8 so raw Unicode characters in JSON output are not
	// corrupted to '?' when Groovy runs as a PHP subprocess on Linux.
	// System.setOut is a JVM-global change and remains active for the caller's println.
	// Only ONCE per JVM: in the long-running Groovy server, re-wrapping on every query stacked one more
	// PrintStream per call - stdout writes got slower and slower and would end in a StackOverflowError.
	synchronized (System) {
		if (System.getProperty('wasql.ctreedb.utf8out') == null) {
			System.setOut(new java.io.PrintStream(System.out, true, 'UTF-8'))
			System.setProperty('wasql.ctreedb.utf8out', '1')
		}
	}

	def sql = null
	def skipErrors = (params.getOrDefault('skiperrors', false)?.toString()?.trim()?.toLowerCase() in ['1', 'true', 'yes', 'on'])
	def fetchSize = ((params.getOrDefault('fetchsize', 1000) ?: 1000).toString().trim() as int)
	def batchSize = ((params.getOrDefault('batchsize', 100) ?: 100).toString().trim() as int)
	def noTrim = (params.getOrDefault('notrim', false)?.toString()?.trim()?.toLowerCase() in ['1', 'true', 'yes', 'on'])
	// Statement timeout. Was hardcoded at 600, which silently capped every caller at
	// 10 minutes with no way to ask for longer. Callers pass querytimeout to override;
	// note db.groovy copies the connection's config.xml attributes over params AFTER
	// the caller's, so a querytimeout attribute on the <database> tag wins over both.
	// The Groovy server sets querytimeout from the caller's own timeout (X-WaSQL-Timeout) when the
	// config does not, so a query PHP has stopped waiting for is cancelled instead of running on.
	def qtRaw = params.querytimeout?.toString()?.trim()
	def queryTimeout = qtRaw?.isInteger() ? (qtRaw as Integer) : 600

	try {
		// Connect
		sql = connect(params)

		// Check if we should write to CSV file
		if (params.containsKey('filename')) {
			def csvFile = new File(params.filename)
			def writer = null
			try {
				writer = csvFile.newWriter('UTF-8')
				// Write UTF-8 BOM (Byte Order Mark) for proper Excel/app recognition
				writer.write('\uFEFF')

				// Use optimized manual ResultSet iteration for CSV output (always fastest)
				def stmt = sql.connection.createStatement()

				// Set fetch size for optimal performance (small size = more resilient)
				if (fetchSize > 0) {
					stmt.setFetchSize(fetchSize)
				}

				// Statement timeout to prevent hanging - see queryTimeout above (0 = no limit)
				if (queryTimeout > 0) {
					stmt.setQueryTimeout(queryTimeout)
				}

				def rs = stmt.executeQuery(query)
				def errorCount = 0
				def successCount = 0
				def consecutiveErrors = 0
				def maxConsecutiveErrors = ((params.getOrDefault('maxerrors', 100) ?: 100).toString().trim() as int) // Allow override, default 100

				try {
					def rsmd = rs.getMetaData()
					def columnCount = rsmd.getColumnCount()

					// Get field names from metadata (only once)
					def fieldNames = (1..columnCount).collect { rsmd.getColumnName(it).toLowerCase() }
					// Write header row
					def headerLine = new StringBuilder()
					fieldNames.eachWithIndex { name, idx ->
						if (idx > 0) headerLine.append(',')
						headerLine.append(escapeCSV(name))
					}
					writer.writeLine(headerLine.toString())

					// Batch buffer for writing
					def batchBuffer = new StringBuilder(batchSize * 200) // Estimate 200 chars per line
					def batchCount = 0

					// Process each row with optimized string building
					while (true) {
						// Groovy Manager cancel: stop between rows - some drivers (c-tree) ignore Connection.abort, so this is what stops them
						if (binding.hasVariable('wasqlCancelled') && binding.getVariable('wasqlCancelled').call()) throw new java.sql.SQLException('request cancelled')
						try {
							if (!rs.next()) break

							// Build CSV line using StringBuilder (much faster than collect + join)
							def line = new StringBuilder(columnCount * 30) // Estimate 30 chars per field

							for (int i = 1; i <= columnCount; i++) {
								if (i > 1) line.append(',')

								try {
									def value = rs.getObject(i)
									if (value != null) {
										def strValue = value.toString()
										if (!noTrim) strValue = strValue.trim()
										line.append(escapeCSV(strValue))
									}
								} catch (Exception e) {
									if (skipErrors) {
										System.err.println("Warning: Error reading column '${fieldNames[i-1]}': ${e.message}")
										// Leave empty field
									} else {
										throw e
									}
								}
							}

							// Add to batch buffer
							batchBuffer.append(line).append('\n')
							batchCount++
							successCount++
							consecutiveErrors = 0 // Reset on success

							// Flush batch when it reaches batchSize
							if (batchCount >= batchSize) {
								writer.write(batchBuffer.toString())
								batchBuffer.setLength(0)
								batchCount = 0
							}

						} catch (SQLException e) {
							if (skipErrors) {
								errorCount++
								consecutiveErrors++
								def errorMsg = e.message?.toLowerCase() ?: ''
								System.err.println("Warning: Skipping row due to error: ${e.message}")

								// Check for fatal cursor errors - stop immediately
								if (errorMsg.contains('cursor not opened') || errorMsg.contains('cursor') && errorMsg.contains('closed')) {
									System.err.println("Error: Fatal cursor error detected. Cursor is broken and cannot continue.")
									System.err.println("Info: Successfully processed ${successCount} rows before cursor failure.")
									break
								}

								// Show progress every 10 errors
								if (errorCount % 10 == 0) {
									System.err.println("Progress: ${successCount} successful, ${errorCount} errors so far...")
								}

								// Only abort if we hit max consecutive errors
								if (consecutiveErrors >= maxConsecutiveErrors) {
									System.err.println("Error: Aborting after ${maxConsecutiveErrors} consecutive errors. Successfully processed ${successCount} rows so far.")
									break
								}
								continue
							} else {
								throw e
							}
						}
					}

					// Write remaining buffered lines
					if (batchCount > 0) {
						writer.write(batchBuffer.toString())
					}

				} finally {
					rs.close()
					stmt.close()
				}

				if (skipErrors && errorCount > 0) {
					System.err.println("Warning: Skipped ${errorCount} rows due to errors. Successfully processed ${successCount} rows.")
				}

				return params.filename
			} finally {
				if (writer != null) {
					writer.close()
				}
			}

		} else {
			// Return list of maps
			// Streaming (Groovy server /query): params.rowsink takes each row as it is read (rowsink << rec) and sends it
			// straight to the caller, so the result set is never held in memory. It also answers size(). Without it,
			// rows collect in a list as before. Only used with format: 'list' (the server's own calls).
			def recs = params.rowsink != null ? params.rowsink : []
			def errorCount = 0
			def consecutiveErrors = 0
			def maxConsecutiveErrors = ((params.getOrDefault('maxerrors', 100) ?: 100).toString().trim() as int) // Allow override, default 100

			if (skipErrors) {
				// Use manual ResultSet iteration for better error handling
				def stmt = sql.connection.createStatement()

				// Set fetch size for optimal performance
				if (fetchSize > 0) {
					stmt.setFetchSize(fetchSize)
				}

				// Statement timeout to prevent hanging - see queryTimeout above (0 = no limit)
				if (queryTimeout > 0) {
					stmt.setQueryTimeout(queryTimeout)
				}

				def rs = stmt.executeQuery(query)

				try {
					def rsmd = rs.getMetaData()
					def columnCount = rsmd.getColumnCount()

					// Get field names from metadata
					def fieldNames = (1..columnCount).collect { rsmd.getColumnName(it).toLowerCase() }
					// Process each row with error handling
					while (true) {
						// Groovy Manager cancel: stop between rows - some drivers (c-tree) ignore Connection.abort, so this is what stops them
						if (binding.hasVariable('wasqlCancelled') && binding.getVariable('wasqlCancelled').call()) throw new java.sql.SQLException('request cancelled')
						try {
							if (!rs.next()) break

							def rec = [:]
							fieldNames.withIndex().each { fieldName, idx ->
								try {
									rec[fieldName] = rs.getObject(idx + 1)
								} catch (Exception e) {
									System.err.println("Warning: Error reading column '${fieldName}': ${e.message}")
									rec[fieldName] = null
								}
							}
							recs << rec
							consecutiveErrors = 0 // Reset on success

						} catch (SQLException e) {
							errorCount++
							consecutiveErrors++
							def errorMsg = e.message?.toLowerCase() ?: ''
							System.err.println("Warning: Skipping row due to error: ${e.message}")

							// Check for fatal cursor errors - stop immediately
							if (errorMsg.contains('cursor not opened') || errorMsg.contains('cursor') && errorMsg.contains('closed')) {
								System.err.println("Error: Fatal cursor error detected. Cursor is broken and cannot continue.")
								System.err.println("Info: Successfully processed ${recs.size()} rows before cursor failure.")
								break
							}

							// Show progress every 10 errors
							if (errorCount % 10 == 0) {
								System.err.println("Progress: ${recs.size()} successful, ${errorCount} errors so far...")
							}

							// Only abort if we hit max consecutive errors
							if (consecutiveErrors >= maxConsecutiveErrors) {
								System.err.println("Error: Aborting after ${maxConsecutiveErrors} consecutive errors. Successfully processed ${recs.size()} rows so far.")
								break
							}
							// Try to continue to next row
							continue
						}
					}
				} finally {
					rs.close()
					stmt.close()
				}

				if (errorCount > 0) {
					System.err.println("Warning: Skipped ${errorCount} rows due to errors. Successfully processed ${recs.size()} rows.")
				}

			} else {
				// Use getObject() directly — the cTree JDBC driver handles charset
				// conversion internally; getBytes() on char columns returns already-
				// corrupted bytes (0x3F) because the driver converts before we can intercept.
				def stmt2 = sql.connection.createStatement()
				if (fetchSize > 0) {
					stmt2.setFetchSize(fetchSize)
				}
				if (queryTimeout > 0) {
					stmt2.setQueryTimeout(queryTimeout)
				}
				def rs2 = stmt2.executeQuery(query)

				try {
					def rsmd2 = rs2.getMetaData()
					def columnCount2 = rsmd2.getColumnCount()
					def fieldNames2 = (1..columnCount2).collect { rsmd2.getColumnName(it).toLowerCase() }

					while (rs2.next()) {
						// Groovy Manager cancel: stop between rows - some drivers (c-tree) ignore Connection.abort, so this is what stops them
						if (binding.hasVariable('wasqlCancelled') && binding.getVariable('wasqlCancelled').call()) throw new java.sql.SQLException('request cancelled')
						def rec = [:]
						for (int i = 1; i <= columnCount2; i++) {
							def fieldName = fieldNames2[i - 1]
							def val = rs2.getObject(i)
							if (val instanceof String && !noTrim) {
								rec[fieldName] = val.trim()
							} else {
								rec[fieldName] = val
							}
						}
						recs << rec
					}
				} finally {
					rs2.close()
					stmt2.close()
				}
			}

			// Return JSON by default, or native format if requested
			def format = params.getOrDefault('format', 'json')
			if (format == 'json') {
				def generator = new JsonGenerator.Options()
					.disableUnicodeEscaping()
					.build()
				return generator.toJson(recs)
			} else {
				return recs
			}
		}

	} catch (Exception err) {
		throw err
	} finally {
		if (sql != null) {
			sql.close()
		}
	}
}

//---------- begin function escapeCSV
/**
* @describe helper function to escape CSV values
* @param params value string
* @return string
*	escaped value
*/
private def escapeCSV(String value) {
	if (value == null) {
		return ''
	}

	// If value contains comma, quote, or newline, wrap in quotes and escape internal quotes
	if (value.contains(',') || value.contains('"') || value.contains('\n') || value.contains('\r')) {
		return '"' + value.replace('"', '""') + '"'
	}

	return value
}

// Export for use as module
return this
