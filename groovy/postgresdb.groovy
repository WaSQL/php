/**
Installation
	Download PostgreSQL JDBC Driver from:
	https://jdbc.postgresql.org/download/

	Or use Gradle/Maven dependency:
		implementation 'org.postgresql:postgresql:42.6.0'

	For standalone usage, place postgresql-x.x.x.jar in the classpath

References
	https://jdbc.postgresql.org/documentation/
	https://www.postgresql.org/docs/current/jdbc.html
*/

import groovy.sql.Sql
import java.sql.SQLException
import groovy.json.JsonOutput
import groovy.json.JsonGenerator

//---------- begin function addIndex
/**
* @describe adds an index to a PostgreSQL table
* @param params params map
*	-table: table name (required)
*	-fields: field(s) to add to index, comma-separated (required)
*	-unique: if present, creates unique index
*	-fulltext: if present, creates fulltext index
*	-name: specific name for index (optional)
* @return boolean
*	true on success, error message string on failure
* @usage
*	params = [
*	'-table': 'states',
*	'-fields': 'code'
*	]
*	ok = postgresdb.addIndex(params)
*/
def addIndex(Map params) {
	// Check required parameters
	if (!params.containsKey('-table')) {
		return "postgresdb.addIndex error: No Table Specified"
	}
	if (!params.containsKey('-fields')) {
		return "postgresdb.addIndex error: No Fields Specified"
	}

	// Check for unique and fulltext
	def unique = ''
	def prefix = ''

	if (params.containsKey('-unique')) {
		unique = ' UNIQUE'
		prefix += 'U'
	}
	if (params.containsKey('-fulltext')) {
		// PostgreSQL uses GIN or GiST indexes for fulltext
		prefix += 'F'
	}

	// Build index name if not passed in
	if (!params.containsKey('-name')) {
		params['-name'] = "${prefix}_${params['-table']}_${params['-fields'].replace(',', '_')}"
	}

	// Create query
	def query = "CREATE ${unique} INDEX IF NOT EXISTS ${params['-name']} ON ${params['-table']} (${params['-fields']})"

	// Execute query
	return executeSQL(query, params)
}

//---------- begin function connect
/**
* @describe creates and returns a database connection
* @param params params map
*	dbhost: database host
*	dbuser: database username
*	dbpass: database password
*	dbname: database name
*	dbport: database port (default: 5432)
*	dbkeepalives: keepalive setting (optional)
*	dbkeepalives_idle: keepalive idle time (optional)
*	dbkeepalives_interval: keepalive interval (optional)
*	dbkeepalives_count: keepalive count (optional)
* @return object
*	connection object
* @usage
*	sql = postgresdb.connect(params)
*/
def connect(Map params) {
	if (!params.dbhost) {
		// throw, never System.exit: inside the Groovy server an exit would kill the daemon and every in-flight query
		throw new IllegalArgumentException("Missing dbhost attribute in database tag named '${params.name}'")
	}

	def dbhost = params.dbhost
	def dbuser = params.dbuser ?: ''
	def dbpass = params.dbpass ?: ''
	def dbname = params.dbname ?: ''
	def dbport = params.dbport ?: '5432'

	try {
		// Build connection URL with optional parameters
		def url = "jdbc:postgresql://${dbhost}:${dbport}/${dbname}"
		// (the keepalive setting used to be put in a map that was never passed to the driver)
		def props = new java.util.Properties()
		props.setProperty('user', dbuser.toString())
		props.setProperty('password', dbpass.toString())

		if (params.dbkeepalives) {
			props.setProperty('tcpKeepAlive', params.dbkeepalives.toString())
		}

		def driver = 'org.postgresql.Driver'
		def sql = binding.hasVariable('wasqlOpenSql') ? binding.getVariable('wasqlOpenSql').call(url, props, driver, params) : Sql.newInstance(url, props, driver)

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
*	ok = postgresdb.executeSQL(query, params)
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
*	ok = postgresdb.executePS(query, ['John Doe', 'john@example.com'], params)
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
*	notrim: if true, skips trimming whitespace from values (faster, default: false)
* @return mixed
*	JSON string (default), List of Maps if format='list', filename string if filename provided, or error message on failure
* @usage
*	json = postgresdb.queryResults(query, params)
*	recs = postgresdb.queryResults(query, params + [format: 'list'])
*	csv = postgresdb.queryResults(query, params + [filename: 'output.csv', fetchsize: 5000])
*/
def queryResults(String query, Map params = [:]) {
	def sql = null
	def skipErrors = (params.getOrDefault('skiperrors', false)?.toString()?.trim()?.toLowerCase() in ['1', 'true', 'yes', 'on'])
	def fetchSize = ((params.getOrDefault('fetchsize', 1000) ?: 1000).toString().trim() as int)
	def batchSize = ((params.getOrDefault('batchsize', 100) ?: 100).toString().trim() as int)
	def noTrim = (params.getOrDefault('notrim', false)?.toString()?.trim()?.toLowerCase() in ['1', 'true', 'yes', 'on'])
	boolean cursorRead = false   // autocommit switched off for cursor-based reading, see below
	boolean failed = false

	try {
		// Connect
		sql = connect(params)
		// Statement timeout in seconds (querytimeout param, 0 = none). The Groovy server sets it just under the
		// caller's own timeout (X-WaSQL-Timeout), so a query the caller stopped waiting for gets cancelled.
		// CSV mode keeps its old 600s default; list mode has never had a cap and still has none unless asked.
		def qtRaw = params.querytimeout?.toString()?.trim()
		int queryTimeout = qtRaw?.isInteger() ? (qtRaw as int) : (params.containsKey('filename') ? 600 : 0)
		// The PostgreSQL driver only honours fetch size (a cursor read in batches) when autocommit is OFF - with autocommit
		// on it pulls the ENTIRE result set into memory first, defeating row streaming and risking OutOfMemoryError.
		// Autocommit off opens a transaction for the read; it is committed after a successful read (so a SELECT that
		// calls a writing function still persists) and rolled back by close() on failure.
		int fetchRows = fetchSize as int
		if (fetchRows > 0) { sql.connection.autoCommit = false; cursorRead = true }
		if (queryTimeout > 0 || fetchRows > 0) {
			sql.withStatement { st ->
				if (queryTimeout > 0) st.queryTimeout = queryTimeout
				if (fetchRows > 0) st.fetchSize = fetchRows
			}
		}

		// Check if we should write to CSV file
		if (params.containsKey('filename')) {
			def csvFile = new File(params.filename)
			def writer = null
			try {
				writer = csvFile.newWriter('UTF-8')
				// Write UTF-8 BOM (Byte Order Mark) for proper Excel/app recognition
				writer.write('\uFEFF')

				// Use optimized manual ResultSet iteration for CSV output
				def stmt = sql.connection.createStatement()

				// Set fetch size for optimal performance
				if (fetchSize > 0) {
					stmt.setFetchSize(fetchSize)
				}

				// Statement timeout - see queryTimeout above (0 = no limit)
				if (queryTimeout > 0) stmt.setQueryTimeout(queryTimeout)

				def rs = stmt.executeQuery(query)
				def errorCount = 0
				def successCount = 0
				def consecutiveErrors = 0
				def maxConsecutiveErrors = 10 // Break out if we get stuck

				try {
					def rsmd = rs.getMetaData()
					def columnCount = rsmd.getColumnCount()

					// Get field names from metadata
					def fieldNames = (1..columnCount).collect { rsmd.getColumnName(it).toLowerCase() }

					// Write header row
					def headerLine = new StringBuilder()
					fieldNames.eachWithIndex { name, idx ->
						if (idx > 0) headerLine.append(',')
						headerLine.append(escapeCSV(name))
					}
					writer.writeLine(headerLine.toString())

					// Batch buffer for writing
					def batchBuffer = new StringBuilder(batchSize * 200)
					def batchCount = 0

					// Process each row with optimized string building
					while (true) {
						// Groovy Manager cancel: stop between rows - some drivers (c-tree) ignore Connection.abort, so this is what stops them
						if (binding.hasVariable('wasqlCancelled') && binding.getVariable('wasqlCancelled').call()) throw new java.sql.SQLException('request cancelled')
						try {
							if (!rs.next()) break

							def line = new StringBuilder(columnCount * 30)

							for (int i = 1; i <= columnCount; i++) {
								if (i > 1) line.append(',')

								try {
									def value = rs.getObject(i)
									if (value != null) {
										def strValue = value.toString()
										if (!noTrim) {
											strValue = strValue.trim()
										}
										line.append(escapeCSV(strValue))
									}
								} catch (Exception e) {
									if (skipErrors) {
										System.err.println("Warning: Error reading column '${fieldNames[i-1]}': ${e.message}")
									} else {
										throw e
									}
								}
							}

							batchBuffer.append(line).append('\n')
							batchCount++
							successCount++
							consecutiveErrors = 0 // Reset on success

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

								// Prevent infinite loops on persistent errors
								if (consecutiveErrors >= maxConsecutiveErrors) {
									System.err.println("Error: Aborting after ${maxConsecutiveErrors} consecutive errors. Possible connection issue or corrupted data.")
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

			// Groovy Manager cancel: stop between rows - some drivers (c-tree) ignore Connection.abort, so this is what stops them.
			// The lookup is done once, not per row. Column names are lower-cased once from the result's metadata (the meta closure
			// runs before the first row) instead of building a Map with toRowResult() and copying it into a second one for every row.
			def cancelled = binding.hasVariable('wasqlCancelled') ? binding.getVariable('wasqlCancelled') : null
			def keys = null
			sql.eachRow(query, { meta ->
				int n = meta.columnCount
				keys = new String[n]
				for (int i = 0; i < n; i++) keys[i] = meta.getColumnLabel(i + 1).toLowerCase()
			}, { row ->
				if (cancelled != null && cancelled.call()) throw new java.sql.SQLException('request cancelled')
				def rec = new LinkedHashMap()
				for (int i = 0; i < keys.length; i++) rec[keys[i]] = row[i]
				recs << rec
			})

			// Return JSON by default, or native format if requested
			def format = params.getOrDefault('format', 'json')
			if (format == 'json') {
				// Use JsonGenerator to output actual UTF-8 characters instead of Unicode escape sequences
				def generator = new JsonGenerator.Options()
					.disableUnicodeEscaping()
					.build()
				return generator.toJson(recs)
			} else {
				return recs
			}
		}

	} catch (Throwable err) {
		failed = true
		throw err
	} finally {
		if (sql != null) {
			// end the read transaction cleanly; on failure close() discards it
			if (cursorRead && !failed) { try { sql.commit() } catch (Exception ignored) {} }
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
