<?php

/*
	sqlite3 Database functions
		http://php.net/manual/en/sqlite3.query.php
		*
*/

//---------- begin function sqliteQuoteIdentifier ----------
/**
* @describe safely quotes table and column names to prevent SQL injection
* @param $identifier string - table or column name
* @return string - safely quoted identifier or false on invalid input
* @usage $safe_table = sqliteQuoteIdentifier($table);
*/
function sqliteQuoteIdentifier($identifier){
	// Remove any existing quotes and whitespace
	$identifier = trim($identifier);
	// Allow schema.table notation
	if(strpos($identifier, '.') !== false){
		$parts = explode('.', $identifier);
		$quoted = array();
		foreach($parts as $part){
			// Only allow alphanumeric, underscore, and basic safe characters
			if(!preg_match('/^[a-zA-Z0-9_]+$/', $part)){
				return false; // Invalid identifier
			}
			$quoted[] = '"' . str_replace('"', '""', $part) . '"';
		}
		return implode('.', $quoted);
	}
	// Single identifier - validate and quote
	if(!preg_match('/^[a-zA-Z0-9_]+$/', $identifier)){
		return false; // Invalid identifier
	}
	return '"' . str_replace('"', '""', $identifier) . '"';
}

//---------- begin function sqliteAddDBIndex--------------------
/**
* @describe add an index to a table
* @param params array
*	-table
*	-fields
*	[-fulltext]
*	[-unique]
*	[-name] name of the index
* @return boolean
* @usage
*	$ok=sqliteAddDBIndex(array('-table'=>$table,'-fields'=>"name",'-unique'=>true));
* 	$ok=sqliteAddDBIndex(array('-table'=>$table,'-fields'=>"name,number",'-unique'=>true));
*/
function sqliteAddDBIndex($params=array()){
	if(!isset($params['-table'])){return 'sqliteAddDBIndex Error: No table';}
	if(!isset($params['-fields'])){return 'sqliteAddDBIndex Error: No fields';}
	if(!is_array($params['-fields'])){$params['-fields']=preg_split('/\,+/',$params['-fields']);}
	//check for schema name
	if(!stringContains($params['-table'],'.')){
		$schema=sqliteGetDBSchema();
		if(strlen($schema)){
			$params['-table']="{$schema}.{$params['-table']}";
		}
	}
	
	//fulltext or unique
	$fulltext=$params['-fulltext']?' FULLTEXT':'';
	$unique=$params['-unique']?' UNIQUE':'';
	//prefix
	$prefix='';
	if(strlen($unique)){$prefix .= 'U';}
	if(strlen($fulltext)){$prefix .= 'F';}
	$prefix.='IDX';
	//name
	$fieldstr=implode('_',$params['-fields']);
	//index names cannot be longer than 64 chars long
	if(strlen($fieldstr) > 60){
    	$fieldstr=substr($fieldstr,0,60);
	}
	if(!isset($params['-name'])){$params['-name']=str_replace('.','_',"{$prefix}_{$params['-table']}_{$fieldstr}");}

	// Validate and quote table name
	$safe_table = sqliteQuoteIdentifier($params['-table']);
	if($safe_table === false){
		return 'sqliteAddDBIndex Error: Invalid table name';
	}

	// Validate and quote index name
	$safe_index = sqliteQuoteIdentifier($params['-name']);
	if($safe_index === false){
		return 'sqliteAddDBIndex Error: Invalid index name';
	}

	// Validate and quote field names
	$safe_fields = array();
	foreach($params['-fields'] as $field){
		$safe_field = sqliteQuoteIdentifier($field);
		if($safe_field === false){
			return 'sqliteAddDBIndex Error: Invalid field name';
		}
		$safe_fields[] = $safe_field;
	}
	$fieldstr = implode(", ", $safe_fields);

	//build and execute
	$query="CREATE {$unique} INDEX IF NOT EXISTS {$safe_index} on {$safe_table} ({$fieldstr})";
	return sqliteExecuteSQL($query);
}

//---------- begin function sqliteAddDBRecords--------------------
/**
* @describe add multiple records into a table
* @param table string - tablename
* @param params array - 
*	[-recs] array - array of records to insert into specified table
*	[-csv] array - csv file of records to insert into specified table
*	[-upsert] string|array - columns to update when a row conflicts, or 'ignore' to skip conflicting rows.
*		Without -upsert, conflicting rows are replaced (INSERT OR REPLACE).
*	[-upserton] string|array - conflict-target columns (a PRIMARY KEY or UNIQUE index); required unless -upsert is 'ignore'
*	[-upsertwhere] string - optional WHERE condition on the DO UPDATE
* @return count int - rows inserted or updated (rows skipped by 'ignore' are not counted); 0 on failure - check dbLastError()
* @usage $ok=sqliteAddDBRecords('comments',array('-csv'=>$afile);
* @usage $ok=sqliteAddDBRecords('comments',array('-recs'=>$recs);
* @usage $ok=sqliteAddDBRecords('comments',array('-recs'=>$recs,'-upsert'=>'body,status','-upserton'=>'comment_id'));
*/
function sqliteAddDBRecords($table='',$params=array()){
	if(!strlen($table)){
		return debugValue("sqliteAddDBRecords Error: No Table");
	}
	if(!isset($params['-chunk'])){$params['-chunk']=1000;}
	$params['-table']=$table;
	//require either -recs or -csv
	if(!isset($params['-recs']) && !isset($params['-csv'])){
		return debugValue("sqliteAddDBRecords Error: either -csv or -recs is required");
	}
	if(isset($params['-csv'])){
		if(!is_file($params['-csv'])){
			return debugValue("sqliteAddDBRecords Error: no such file: {$params['-csv']}");
		}
		return processCSVLines($params['-csv'],'sqliteAddDBRecordsProcess',$params);
	}
	elseif(isset($params['-recs'])){
		if(!is_array($params['-recs'])){
			return debugValue("sqliteAddDBRecords Error: no recs");
		}
		elseif(!count($params['-recs'])){
			return debugValue("sqliteAddDBRecords Error: no recs");
		}
		return sqliteAddDBRecordsProcess($params['-recs'],$params);
	}
}
//---------- begin function sqliteBuildUpsertClause--------------------
/**
* @describe builds the ON CONFLICT clause for sqliteAddDBRecordsProcess from -upsert/-upserton/-upsertwhere
*	Column names are matched case-insensitively against $fieldinfo and quoted. -upsert fields that are not
*	columns are skipped (same as postgresqlAddDBRecords). -upsertwhere is raw SQL from the caller.
* @param params array
*	[-upsert] string|array - comma list of columns to update on conflict, or 'ignore' to skip conflicting rows
*	[-upserton] string|array - comma list of conflict-target columns (required unless -upsert is 'ignore')
*	[-upsertwhere] string - optional WHERE for the DO UPDATE
* @param fieldinfo array - from sqliteGetDBFieldInfo (lowercase column => info)
* @return string - '' when -upsert is not set, the clause on success, or a string starting
*	'sqliteBuildUpsertClause Error' on bad input
* @usage $clause=sqliteBuildUpsertClause(array('-upsert'=>'amt,qty','-upserton'=>'emp'),$fieldinfo);
*/
function sqliteBuildUpsertClause($params,$fieldinfo){
	if(!isset($params['-upsert']) || (!is_array($params['-upsert']) && !strlen(trim($params['-upsert'])))){
		return '';
	}
	$upsert=is_array($params['-upsert'])?$params['-upsert']:preg_split('/\,/',$params['-upsert']);
	$upsert=array_values(array_filter(array_map('trim',$upsert),'strlen'));
	//conflict target
	$target='';
	if(isset($params['-upserton'])){
		$on=is_array($params['-upserton'])?$params['-upserton']:preg_split('/\,/',$params['-upserton']);
		$safe_on=array();
		foreach($on as $fld){
			$fld=trim($fld);
			if(!strlen($fld)){continue;}
			$lk=strtolower($fld);
			$safe=isset($fieldinfo[$lk])?sqliteQuoteIdentifier($fieldinfo[$lk]['name']):false;
			if($safe===false){
				return "sqliteBuildUpsertClause Error: -upserton column '{$fld}' is not a column in this table";
			}
			$safe_on[]=$safe;
		}
		if(count($safe_on)){$target='('.implode(',',$safe_on).')';}
	}
	if(count($upsert) && strtolower($upsert[0])=='ignore'){
		//SQLite allows DO NOTHING with no conflict target (ignores any uniqueness conflict)
		return strlen($target)?"ON CONFLICT {$target} DO NOTHING":"ON CONFLICT DO NOTHING";
	}
	if(!strlen($target)){
		return "sqliteBuildUpsertClause Error: -upserton is required when -upsert lists columns to update";
	}
	$sets=array();
	foreach($upsert as $fld){
		$lk=strtolower($fld);
		if(!isset($fieldinfo[$lk])){continue;}
		$safe=sqliteQuoteIdentifier($fieldinfo[$lk]['name']);
		if($safe===false){continue;}
		$sets[]="{$safe}=excluded.{$safe}";
	}
	if(!count($sets)){
		return "sqliteBuildUpsertClause Error: none of the -upsert columns (".implode(',',$upsert).") are columns in this table";
	}
	$clause="ON CONFLICT {$target} DO UPDATE SET ".implode(', ',$sets);
	if(isset($params['-upsertwhere']) && strlen(trim($params['-upsertwhere']))){
		$clause.=" WHERE {$params['-upsertwhere']}";
	}
	return $clause;
}
/**
* @describe inserts a batch of records into $params['-table'] - worker for sqliteAddDBRecords
*	Record keys are matched to table columns case-insensitively; keys with no matching column are ignored.
*	Failures are recorded in $DATABASE['_lastquery']['error'] so dbLastError() reports them.
* @param recs array - records to insert
* @param params array - -table (required), plus optional -map, -map2json, -upsert, -upserton, -upsertwhere
* @return int number of rows inserted (0 on failure - check dbLastError())
* @usage $cnt=sqliteAddDBRecordsProcess($recs,array('-table'=>'comments'));
*/
function sqliteAddDBRecordsProcess($recs,$params=array()){
	global $DATABASE;
	global $CONFIG;
	$DATABASE['_lastquery']=array(
		'start'=>microtime(true),
		'stop'=>0,
		'time'=>0,
		'error'=>'',
		'query'=>'',
		'function'=>'sqliteAddDBRecordsProcess'
	);
	if(!isset($params['-table'])){
		$DATABASE['_lastquery']['error']="sqliteAddDBRecordsProcess Error: no table";
		debugValue($DATABASE['_lastquery']['error']);
		return 0;
	}
	if(!is_array($recs) || !count($recs)){
		$DATABASE['_lastquery']['error']="sqliteAddDBRecordsProcess Error: recs is empty";
		debugValue($DATABASE['_lastquery']['error']);
		return 0;
	}
	$table=$params['-table'];

	// Validate and quote table name
	$safe_table = sqliteQuoteIdentifier($table);
	if($safe_table === false){
		$DATABASE['_lastquery']['error']="sqliteAddDBRecordsProcess Error: Invalid table name";
		debugValue($DATABASE['_lastquery']['error']);
		return 0;
	}

	$fieldinfo=sqliteGetDBFieldInfo($table,1);
	//indexes must be normal - fix if not
	$recs=array_values($recs);
	//if -map then remap specified fields
	if(isset($params['-map'])){
		foreach($recs as $i=>$rec){
			foreach($rec as $k=>$v){
				if(isset($params['-map'][$k])){
					unset($recs[$i][$k]);
					$k=$params['-map'][$k];
					$recs[$i][$k]=$v;
				}
			}
		}
	}
	//if -map2json then map the whole record to this field
	if(isset($params['-map2json'])){
		$jsonkey=$params['-map2json'];
		foreach($recs as $i=>$rec){
			$recs[$i]=array($jsonkey=>$rec);
		}
	}
	//fields: record key => real column name, taken from the first record.
	//fieldinfo keys are lowercased, so match case-insensitively and write to the column's real name
	$fields=array();
	$first_rec=$recs[0];
	foreach($first_rec as $k=>$v){
		$lk=strtolower($k);
		if(!isset($fieldinfo[$lk])){continue;}
		if(in_array($fieldinfo[$lk]['name'],$fields)){continue;}
		$fields[$k]=$fieldinfo[$lk]['name'];
	}
	if(!count($fields)){
		$DATABASE['_lastquery']['error']="sqliteAddDBRecordsProcess Error: no keys in the first record match a column in {$table}";
		debugValue(array(
			'function'=>'sqliteAddDBRecordsProcess',
			'message'=>$DATABASE['_lastquery']['error'],
			'first_rec'=>$first_rec,
			'fieldinfo_keys'=>array_keys($fieldinfo)
		));
		return 0;
	}

	// Validate and quote field names
	$safe_fields = array();
	foreach($fields as $k=>$fld){
		$safe_field = sqliteQuoteIdentifier($fld);
		if($safe_field === false){
			$DATABASE['_lastquery']['error']="sqliteAddDBRecordsProcess Error: Invalid field name: {$fld}";
			debugValue($DATABASE['_lastquery']['error']);
			return 0;
		}
		$safe_fields[$k] = $safe_field;
	}
	$fieldstr = implode(',', array_values($safe_fields));
	//-upsert/-upserton -> ON CONFLICT clause ('' when not upserting); shared by the JSON and fallback paths
	$upsert=sqliteBuildUpsertClause($params,$fieldinfo);
	if(stringBeginsWith($upsert,'sqliteBuildUpsertClause Error')){
		$DATABASE['_lastquery']['error']=$upsert;
		debugValue($upsert);
		return 0;
	}

	//if possible use the JSON way so we can insert more efficiently
	$jsonstr=encodeJSON($recs,JSON_UNESCAPED_UNICODE);
	if(strlen($jsonstr)){
		$extracts=array();
		foreach($safe_fields as $k=>$safe_field){
			//quote the JSON path key so keys with spaces/dots still resolve; escape for the SQL literal
			$jsonpath=str_replace(array('\\','"'),array('\\\\','\\"'),$k);
			$jsonpath=str_replace("'","''",$jsonpath);
			$extracts[]="JSON_EXTRACT(value,'\$.\"{$jsonpath}\"') as {$safe_field}";
		}
		$extractstr=implode(','.PHP_EOL,$extracts);
		//no RETURNING: it needs SQLite 3.35+ (bug #92), and PHP's SQLite3Stmt::execute() steps the
		//statement then resets it, so a RETURNING insert re-ran on the first fetchArray() - every row went in twice
		if(strlen($upsert)){
			//INSERT ... SELECT needs a WHERE before ON CONFLICT, else SQLite parses ON as a join constraint
			$query=<<<ENDOFQUERY
			INSERT INTO {$safe_table} ({$fieldstr})
			  SELECT
			    {$extractstr}
			  FROM JSON_EACH(?)
			  WHERE true
			{$upsert}
ENDOFQUERY;
		}
		else{
			$query=<<<ENDOFQUERY
			INSERT OR REPLACE INTO {$safe_table} ({$fieldstr})
			  SELECT
			    {$extractstr}
			  FROM JSON_EACH(?)
ENDOFQUERY;
		}
		$DATABASE['_lastquery']['query']=$query;
		$dbh_sqlite=sqliteDBConnect($params);
		if(!$dbh_sqlite){
			$err=isset($CONFIG['sqlite_error'])?$CONFIG['sqlite_error']:'unknown';
			$DATABASE['_lastquery']['error']="sqliteAddDBRecordsProcess connect error: {$err}";
			debugValue($DATABASE['_lastquery']);
			return 0;
		}
		//enable exceptions
		$dbh_sqlite->enableExceptions(true);
		try{
			$stmt=$dbh_sqlite->prepare($query);
			//bind the jsonstring to the prepared statement
			$stmt->bindParam(1,$jsonstr,SQLITE3_TEXT);
			$results=$stmt->execute();
			$count=$dbh_sqlite->changes();
			if(is_object($results)){$results->finalize();}
			$stmt->close();
			$DATABASE['_lastquery']['stop']=microtime(true);
			$DATABASE['_lastquery']['time']=$DATABASE['_lastquery']['stop']-$DATABASE['_lastquery']['start'];
			return $count;
		}
		catch (Exception $e) {
			$DATABASE['_lastquery']['error']=$e->getMessage();
			$DATABASE['_lastquery']['stop']=microtime(true);
			debugValue(array(
				'function'=>'sqliteAddDBRecordsProcess',
				'message'=>'query failed',
				'error'=>$DATABASE['_lastquery']['error'],
				'query'=>$query
			));
			return 0;
		}
	}
	//JSON encoding failed (e.g. invalid UTF-8) - fall back to a literal multi-row INSERT
	$query="INSERT INTO {$safe_table} ({$fieldstr}) VALUES ".PHP_EOL;
	$values=array();
	foreach($recs as $rec){
		//build each row in $fields order so values always line up with the column list
		$row=array();
		foreach($fields as $k=>$fld){
			$v=isset($rec[$k])?$rec[$k]:null;
			if(is_array($v)){$v=json_encode($v);}
			if(is_null($v) || !strlen((string)$v)){
				$row[]='NULL';
			}
			else{
				$v=sqliteEscapeString($v);
				$row[]="'{$v}'";
			}
		}
		$values[]='('.implode(',',$row).')';
	}
	$query.=implode(','.PHP_EOL,$values);
	if(strlen($upsert)){
		$query.=PHP_EOL.$upsert;
	}
	//sqliteExecuteSQL records its own _lastquery (incl. error) for dbLastError()
	$ok=sqliteExecuteSQL($query);
	if(!$ok){return 0;}
	return count($values);
}
//---------- begin function sqliteAddDBFields--------------------
/**
* @describe adds fields to given table
* @param table string - name of table to alter
* @param params array - list of field/attributes to edit
* @return array - name,type,query,result for each field set
* @usage
*	$ok=sqliteAddDBFields('comments',array('comment'=>"varchar(1000) NULL"));
*/
function sqliteAddDBFields($table,$fields=array(),$maintain_order=1){
	// Validate and quote table name
	$safe_table = sqliteQuoteIdentifier($table);
	if($safe_table === false){
		return array(array('error'=>'sqliteAddDBFields Error: Invalid table name'));
	}

	$recs=array();
	foreach($fields as $name=>$type){
		// Validate and quote field name
		$safe_field = sqliteQuoteIdentifier($name);
		if($safe_field === false){
			$recs[]=array('name'=>$name,'type'=>$type,'error'=>'Invalid field name');
			continue;
		}

		$crec=array('name'=>$name,'type'=>$type);
		$crec['query']="ALTER TABLE {$safe_table} ADD COLUMN {$safe_field} ".sqliteColumnAttributes($type);
		$err=sqliteAlterDBTableExec(array($crec['query']));
		$crec['result']=strlen($err)?0:1;
		if(strlen($err)){$crec['error']=$err;}
		$recs[]=$crec;
	}
	return $recs;
}
//---------- begin function sqliteDropDBFields--------------------
/**
* @describe drops fields to given table
* @param table string - name of table to alter
* @param params array - list of fields
* @return array - name,query,result for each field
* @usage
*	$ok=sqliteDropDBFields('comments',array('comment','age'));
*/
function sqliteDropDBFields($table,$fields=array()){
	// Validate and quote table name
	$safe_table = sqliteQuoteIdentifier($table);
	if($safe_table === false){
		return array(array('error'=>'sqliteDropDBFields Error: Invalid table name'));
	}

	$recs=array();
	foreach($fields as $name){
		// Validate and quote field name
		$safe_field = sqliteQuoteIdentifier($name);
		if($safe_field === false){
			$recs[]=array('name'=>$name,'error'=>'Invalid field name');
			continue;
		}

		$crec=array('name'=>$name);
		$crec['query']="ALTER TABLE {$safe_table} DROP COLUMN {$safe_field}";
		$err=sqliteAlterDBTableExec(array($crec['query']));
		$crec['result']=strlen($err)?0:1;
		if(strlen($err)){$crec['error']=$err;}
		$recs[]=$crec;
	}
	return $recs;
}
//---------- begin function sqliteColumnAttributes ----------
/**
* @describe removes the MySQL COMMENT clause from column attributes, since sqlite does not have one
* @param str string - i.e. "int NULL COMMENT 'age in years'"
* @return string
* @exclude  - this function is for internal use and thus excluded from the manual
* @usage $type=sqliteColumnAttributes($type);
*/
function sqliteColumnAttributes($str){
	return trim(preg_replace("/\\s+COMMENT\\s+'(?:[^']|'')*'/i",'',(string)$str));
}
//---------- begin function sqliteAlterDBTableExec ----------
/**
* @describe runs ALTER TABLE statements as one unit: if any fails, none of them take effect
* @param queries array - one statement for each column, since sqlite does not take more
* @return string - blank on success, otherwise the error
* @exclude  - this function is for internal use and thus excluded from the manual
* @usage $err=sqliteAlterDBTableExec($queries);
*/
function sqliteAlterDBTableExec($queries){
	global $DATABASE;
	global $sqliteGetDBFieldInfoCache;
	$dbh_sqlite=sqliteDBConnect();
	if(!is_object($dbh_sqlite)){return 'unable to connect';}
	$dbh_sqlite->enableExceptions(true);
	$start=microtime(true);
	$err='';
	$query='';
	$saved=0;
	try{
		//a savepoint also works inside a transaction the caller has open
		$dbh_sqlite->exec('SAVEPOINT wasql_alter');
		$saved=1;
		foreach($queries as $query){$dbh_sqlite->exec($query);}
		$dbh_sqlite->exec('RELEASE wasql_alter');
	}
	catch(Exception $e){
		$err=$e->getMessage();
		if($saved==1){
			try{
				$dbh_sqlite->exec('ROLLBACK TO wasql_alter');
				$dbh_sqlite->exec('RELEASE wasql_alter');
			}
			catch(Exception $e2){$err.='; '.$e2->getMessage();}
		}
	}
	$stop=microtime(true);
	$DATABASE['_lastquery']=array(
		'start'=>$start,
		'stop'=>$stop,
		'time'=>$stop-$start,
		'error'=>$err,
		'query'=>strlen($err)?$query:implode('; ',$queries),
		'function'=>'sqliteAlterDBTableExec'
	);
	if(strlen($err)){debugValue($DATABASE['_lastquery']);}
	//the table may look different now
	$sqliteGetDBFieldInfoCache=array();
	clearDBCache(array('databaseTables','getDBFieldInfo','isDBTable'));
	return $err;
}
//---------- begin function sqliteAlterDBTable--------------------
/**
* @describe changes a table to have the given fields: adds the missing ones and DROPS the ones that are not listed.
*	WaSQL fields (names that start with an underscore) are never dropped. All of it happens or none of it.
*	SQLite cannot change the type of an existing field, so a different type is left as it is with a debugValue note
* @param table string - name of table to alter
* @param params array - complete list of field/attributes the table should have
* @return mixed - 1 on success, 'Nothing changed', or an error string on failure
* @usage
*	$ok=sqliteAlterDBTable('comments',array('name'=>"varchar(50) NULL",'comment'=>"varchar(1000) NULL"));
*/
function sqliteAlterDBTable($table,$fields=array(),$maintain_order=1){
	global $CONFIG;
	global $sqliteGetDBFieldInfoCache;
	// Validate and quote table name
	$safe_table = sqliteQuoteIdentifier($table);
	if($safe_table === false){return 'sqliteAlterDBTable Error: Invalid table name';}
	//an empty list would drop every field
	if(!is_array($fields) || !count($fields)){return 'No params';}
	$sqliteGetDBFieldInfoCache=array();
	$info=sqliteGetDBFieldInfo($table);
	if(!is_array($info) || !count($info)){return "No such table: {$table}";}
	$queries=array();
	$wanted=array();
	$added=array();
	$kept=array();
	foreach($fields as $name=>$type){
		//same clean up as sqliteCreateDBTable
		$name=str_replace(' ','_',strtolower(trim($name)));
		$safe_field = sqliteQuoteIdentifier($name);
		if($safe_field === false){return "sqliteAlterDBTable Error: Invalid field name: {$name}";}
		$wanted[$name]=1;
		$attributes=sqliteColumnAttributes($type);
		if(isset($info[$name])){
			$current=strtolower(trim((string)$info[$name]['_dbtype']));
			if(strlen($current) && !stringBeginsWith(strtolower($attributes),$current)){$kept[]="{$name}: {$current}";}
			continue;
		}
		$queries[]="ALTER TABLE {$safe_table} ADD COLUMN {$safe_field} {$attributes}";
		$added[$name]=$type;
	}
	foreach($info as $name=>$finfo){
		if(isset($wanted[$name]) || stringBeginsWith($name,'_')){continue;}
		$safe_field = sqliteQuoteIdentifier($finfo['name']);
		if($safe_field === false){return "sqliteAlterDBTable Error: Invalid field name: {$finfo['name']}";}
		$queries[]="ALTER TABLE {$safe_table} DROP COLUMN {$safe_field}";
	}
	if(count($kept)){debugValue("sqliteAlterDBTable - {$table}: sqlite cannot change the type of an existing field. Kept ".implode(', ',$kept));}
	if(!count($queries)){return 'Nothing changed';}
	$err=sqliteAlterDBTableExec($queries);
	if(strlen($err)){return "sqliteAlterDBTable Error: {$err}";}
	//meta data lives in the main database, so skip it for a named connection
	if(isSqlite() && !isset($CONFIG['db'])){
		foreach($added as $name=>$type){instantDBMeta($table,$name,$type);}
	}
	return 1;
}
function sqliteEscapeString($str){
	$str = str_replace("'","''",$str);
	return $str;
}
//---------- begin function sqliteGetTableDDL ----------
/**
* @describe returns create script for specified table
* @param table string - tablename
* @param [schema] string - schema. defaults to dbschema specified in config
* @return string
* @usage $createsql=sqliteGetTableDDL('sample');
*/
function sqliteGetTableDDL($table,$schema=''){
	$table=strtolower($table);
	// Validate table name (no quotes needed for WHERE comparison with string literal)
	if(!preg_match('/^[a-zA-Z0-9_\.]+$/', $table)){
		return 'sqliteGetTableDDL Error: Invalid table name';
	}
	// Escape single quotes for SQL string literal
	$escaped_table = str_replace("'", "''", $table);
	$query=<<<ENDOFQUERY
		SELECT sql
		FROM sqlite_master
		WHERE lower(name)='{$escaped_table}'
ENDOFQUERY;
	$recs=sqliteQueryResults($query);
	if(isset($recs[0]['sql'])){
		return $recs[0]['sql'];
	}
	return $recs;
}
//---------- begin function sqliteGetAllTableFields ----------
/**
* @describe returns fields of all tables with the table name as the index
* @param [$schema] string - schema. defaults to dbschema specified in config
* @return array
* @usage $allfields=sqliteGetAllTableFields();
*/
function sqliteGetAllTableFields($schema=''){
	global $databaseCache;
	global $CONFIG;
	$cachekey=sha1(json_encode($CONFIG).'sqliteGetAllTableFields');
	if(isset($databaseCache[$cachekey])){
		return $databaseCache[$cachekey];
	}
	$query=<<<ENDOFQUERY
		SELECT 
			m.tbl_name as table_name,
			pti.name as field_name,
			pti.type as field_type
		FROM sqlite_master AS m,
		    pragma_table_info(m.tbl_name) AS pti
		WHERE 
			m.type = 'table'
		GROUP BY
			m.tbl_name,
			pti.name,
			pti.type
		ORDER BY 1,2
ENDOFQUERY;
	$recs=sqliteQueryResults($query);
	$databaseCache[$cachekey]=array();
	foreach($recs as $rec){
		$table=strtolower($rec['table_name']);
		$field=strtolower($rec['field_name']);
		$type=strtolower($rec['type_name']);
		$databaseCache[$cachekey][$table][]=$rec;
	}
	return $databaseCache[$cachekey];
}
//---------- begin function sqliteGetAllTableIndexes ----------
/**
* @describe returns indexes of all tables with the table name as the index
* @param [$schema] string - schema. defaults to dbschema specified in config
* @return array
* @usage $allindexes=sqliteGetAllTableIndexes();
*/
function sqliteGetAllTableIndexes($schema=''){
	global $databaseCache;
	global $CONFIG;
	$cachekey=sha1(json_encode($CONFIG).'sqliteGetAllTableIndexes');
	if(isset($databaseCache[$cachekey])){
		return $databaseCache[$cachekey];
	}
	//key_name,column_name,seq_in_index,non_unique
	$query=<<<ENDOFQUERY
	SELECT 
		m.tbl_name as table_name,
		il.name as index_name,
		group_concat(ii.name) as index_keys,
		il.[unique] as is_unique
  	FROM sqlite_master AS m,
	    pragma_index_list(m.name) AS il,
	    pragma_index_info(il.name) AS ii
 	WHERE 
 		m.type = 'table'
 	GROUP BY
 		m.tbl_name,
		il.name,
		il.[unique]
 	ORDER BY 1,2
ENDOFQUERY;
	$recs=sqliteQueryResults($query);
	//echo "{$CONFIG['db']}--{$schema}".$query.'<hr>'.printValue($recs);exit;
	$databaseCache[$cachekey]=array();
	foreach($recs as $rec){
		$table=strtolower($rec['table_name']);
		$databaseCache[$cachekey][$table][]=$rec;
	}
	return $databaseCache[$cachekey];
}
function sqliteGetDBSchema(){
	global $CONFIG;
	global $DATABASE;
	$params=sqliteParseConnectParams();
	if(isset($CONFIG['db']) && isset($DATABASE[$CONFIG['db']]['dbschema'])){
		return $DATABASE[$CONFIG['db']]['dbschema'];
	}
	elseif(isset($CONFIG['dbschema'])){return $CONFIG['dbschema'];}
	elseif(isset($CONFIG['-dbschema'])){return $CONFIG['-dbschema'];}
	elseif(isset($CONFIG['schema'])){return $CONFIG['schema'];}
	elseif(isset($CONFIG['-schema'])){return $CONFIG['-schema'];}
	elseif(isset($CONFIG['sqlite_dbschema'])){return $CONFIG['sqlite_dbschema'];}
	elseif(isset($CONFIG['sqlite_schema'])){return $CONFIG['sqlite_schema'];}
	return '';
}
//---------- begin function sqliteGetDBRecordById--------------------
/**
* @describe returns a single multi-dimensional record with said id in said table
* @param table string - tablename
* @param id integer - record ID of record
* @param relate boolean - defaults to true
* @param fields string - defaults to blank
* @return array
* @usage $rec=sqliteGetDBRecordById('comments',7);
*/
function sqliteGetDBRecordById($table='',$id=0,$relate=1,$fields=""){
	if(!strlen($table)){return "sqliteGetDBRecordById Error: No Table";}
	if($id == 0){return "sqliteGetDBRecordById Error: No ID";}
	$recopts=array('-table'=>$table,'_id'=>$id);
	if($relate){$recopts['-relate']=1;}
	if(strlen($fields)){$recopts['-fields']=$fields;}
	$rec=sqliteGetDBRecord($recopts);
	return $rec;
}
//---------- begin function sqliteEditDBRecordById--------------------
/**
* @describe edits a record with said id in said table
* @param table string - tablename
* @param id mixed - record ID of record or a comma separated list of ids
* @param params array - field=>value pairs to edit in this record
* @return boolean
* @usage $ok=sqliteEditDBRecordById('comments',7,array('name'=>'bob'));
*/
function sqliteEditDBRecordById($table='',$id=0,$params=array()){
	if(!strlen($table)){
		return debugValue("sqliteEditDBRecordById Error: No Table");
	}
	//allow id to be a number or a set of numbers
	$ids=array();
	if(is_array($id)){
		foreach($id as $i){
			if(isNum($i) && !in_array($i,$ids)){$ids[]=$i;}
		}
	}
	else{
		$id=preg_split('/[\,\:]+/',$id);
		foreach($id as $i){
			if(isNum($i) && !in_array($i,$ids)){$ids[]=$i;}
		}
	}
	if(!count($ids)){return debugValue("sqliteEditDBRecordById Error: invalid ID(s)");}
	if(!is_array($params) || !count($params)){return debugValue("sqliteEditDBRecordById Error: No params");}
	if(isset($params[0])){return debugValue("sqliteEditDBRecordById Error: invalid params");}
	$idstr=implode(',',$ids);
	$params['-table']=$table;
	$params['-where']="_id in ({$idstr})";
	$recopts=array('-table'=>$table,'_id'=>$id);
	return sqliteEditDBRecord($params);
}
//---------- begin function sqliteDelDBRecord ----------
/**
* @describe deletes records in table that match -where clause
* @param params array
*	-table string - name of table
*	-where string - where clause to filter what records are deleted
* @return boolean
* @usage $id=sqliteDelDBRecord(array('-table'=> '_tabledata','-where'=> "_id=4"));
*/
function sqliteDelDBRecord($params=array()){
	global $USER;
	if(!isset($params['-table'])){return 'sqliteDelDBRecord error: No table specified.';}
	if(!isset($params['-where'])){return 'sqliteDelDBRecord Error: No where';}
	//check for schema name
	if(!stringContains($params['-table'],'.')){
		$schema=sqliteGetDBSchema();
		if(strlen($schema)){
			$params['-table']="{$schema}.{$params['-table']}";
		}
	}

	// Validate and quote table name
	$safe_table = sqliteQuoteIdentifier($params['-table']);
	if($safe_table === false){
		return 'sqliteDelDBRecord Error: Invalid table name';
	}

	$query="delete from {$safe_table} where " . $params['-where'];
	return sqliteExecuteSQL($query);
}
//---------- begin function sqliteDelDBRecordById--------------------
/**
* @describe deletes a record with said id in said table
* @param table string - tablename
* @param id mixed - record ID of record or a comma separated list of ids
* @return boolean
* @usage $ok=sqliteDelDBRecordById('comments',7,array('name'=>'bob'));
*/
function sqliteDelDBRecordById($table='',$id=0){
	if(!strlen($table)){
		return debugValue("sqliteDelDBRecordById Error: No Table");
	}
	//allow id to be a number or a set of numbers
	$ids=array();
	if(is_array($id)){
		foreach($id as $i){
			if(isNum($i) && !in_array($i,$ids)){$ids[]=$i;}
		}
	}
	else{
		$id=preg_split('/[\,\:]+/',$id);
		foreach($id as $i){
			if(isNum($i) && !in_array($i,$ids)){$ids[]=$i;}
		}
	}
	if(!count($ids)){return debugValue("sqliteDelDBRecordById Error: invalid ID(s)");}
	$idstr=implode(',',$ids);
	$params=array();
	$params['-table']=$table;
	$params['-where']="_id in ({$idstr})";
	$recopts=array('-table'=>$table,'_id'=>$id);
	return sqliteDelDBRecord($params);
}
//---------- begin function sqliteCreateDBTable--------------------
/**
* @describe creates table with specified fields
* @param table string - name of table to alter
* @param params array - list of field/attributes to add
* @return mixed - 1 on success, error string on failure
* @usage
*	$ok=sqliteCreateDBTable($table,array($field=>"varchar(255) NULL",$field2=>"int NOT NULL"));
*/
function sqliteCreateDBTable($table='',$fields=array()){
	if(strlen($table)==0){return "sqliteCreateDBTable error: No table";}
	if(count($fields)==0){return "sqliteCreateDBTable error: No fields";}
	if(sqliteIsDBTable($table)){return 0;}
	global $CONFIG;
	//verify the wasql fields are there. if not add them
	if(!isset($fields['_id'])){$fields['_id']=databasePrimaryKeyFieldString();}
	if(!isset($fields['_cdate'])){
		$fields['_cdate']=databaseDataType('datetime').databaseDateTimeNow();
	}
	if(!isset($fields['_cuser'])){$fields['_cuser']="INT NOT NULL";}
	if(!isset($fields['_edate'])){
		$fields['_edate']=databaseDataType('datetime')." NULL";
	}
	if(!isset($fields['_euser'])){$fields['_euser']="INT NULL";}
	//lowercase the tablename and replace spaces with underscores
	$table=strtolower(trim($table));
	$table=str_replace(' ','_',$table);

	// Validate and quote table name
	$safe_table = sqliteQuoteIdentifier($table);
	if($safe_table === false){
		return 'sqliteCreateDBTable Error: Invalid table name';
	}

	$query="create table {$safe_table} (";
	//echo printValue($fields);exit;
	foreach($fields as $field=>$attributes){
		//lowercase the fieldname and replace spaces with underscores
		$field=strtolower(trim($field));
		$field=str_replace(' ','_',$field);

		// Validate and quote field name
		$safe_field = sqliteQuoteIdentifier($field);
		if($safe_field === false){
			return "sqliteCreateDBTable Error: Invalid field name: {$field}";
		}

		$query .= "{$safe_field} {$attributes},";
   	}
    $query=preg_replace('/\,$/','',$query);
    $query .= ")";
	$query_result=sqliteExecuteSQL($query);
	//clear the cache
	clearDBCache(array('databaseTables','getDBFieldInfo','isDBTable'));
  	if(!isset($query_result['error']) && $query_result==true){
		//success creating table.  Now go through the fields and create any instant meta data found
		foreach($fields as $field=>$attributes){
        	instantDBMeta($table,$field,$attributes); // Fixed: was $ori_table
		}
		return 1;
	}
  	else{
		return setWasqlError(debug_backtrace(),getDBError(),$query);
	}
}

function sqliteGetDBIndexes($tablename=''){
	return sqliteGetDBTableIndexes($tablename);
}
function sqliteGetDBTableIndexes($tablename=''){
	global $databaseCache;
	global $CONFIG;
	//two databases can have a table with the same name
	$cachekey=(isset($CONFIG['db'])?$CONFIG['db']:'').':'.$tablename;
	if(isset($databaseCache['sqliteGetDBTableIndexes'][$cachekey])){
		return $databaseCache['sqliteGetDBTableIndexes'][$cachekey];
	}
	$filter='';
	if(strlen($tablename)){
		// Validate table name for filter
		if(!preg_match('/^[a-zA-Z0-9_\.]+$/', $tablename)){
			return array();
		}
		// Escape single quotes for SQL string literal
		$escaped_tablename = str_replace("'", "''", $tablename);
		$filter="and m.tbl_name = '{$escaped_tablename}'";
	}
	$query=<<<ENDOFQUERY
	SELECT
		m.tbl_name as table_name,
		il.name as key_name,
		ii.name as column_name,
		CASE il.origin when 'pk' then 1 else 0 END as is_primary,
		CASE il.[unique] when 1 then 0 else 1 END as non_unique,
		il.[unique] as is_unique,
		il.partial,
		il.seq as seq_in_index
  	FROM sqlite_master AS m,
	    pragma_index_list(m.name) AS il,
	    pragma_index_info(il.name) AS ii
 	WHERE
 		m.type = 'table'
 		{$filter}
 	GROUP BY
 		m.tbl_name,
		il.name,
		ii.name,
		il.origin,
		il.partial,
		il.seq
 	ORDER BY 1,6
ENDOFQUERY;
	$recs=sqliteQueryResults($query);
	$databaseCache['sqliteGetDBTableIndexes'][$cachekey]=$recs;
	return $databaseCache['sqliteGetDBTableIndexes'][$cachekey];
}

//---------- begin function sqliteListRecords
/**
* @describe returns an html table of records from a sqlite database. refer to databaseListRecords
*/
function sqliteListRecords($params=array()){
	$params['-database']='sqlite';
	return databaseListRecords($params);
}
//---------- begin function sqliteParseConnectParams ----------
/**
* @describe parses the params array and checks in the CONFIG if missing
* @param $params array - These can also be set in the CONFIG file with dbname_sqlite,dbuser_sqlite, and dbpass_sqlite
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* @return $params array
* @usage $params=sqliteParseConnectParams($params);
*/
function sqliteParseConnectParams($params=array()){
	if(!is_array($params)){$params=array();}
	global $CONFIG;
	global $DATABASE;
	global $USER;
	if(isset($CONFIG['db']) && isset($DATABASE[$CONFIG['db']])){
		foreach($CONFIG as $k=>$v){
			if(preg_match('/^sqlite/i',$k)){unset($CONFIG[$k]);}
		}
		foreach($DATABASE[$CONFIG['db']] as $k=>$v){
			$params["-{$k}"]=$v;
		}
	}
	//check for user specific
	//as the main database this runs before user.php is loaded (bug #110)
	if(isset($USER['_id']) && isset($USER['username']) && strlen($USER['username'])){
		foreach($params as $k=>$v){
			if(stringEndsWith($k,"_{$USER['username']}")){
				$nk=str_replace("_{$USER['username']}",'',$k);
				unset($params[$k]);
				$params[$nk]=$v;
			}
		}
	}
	//dbname
	if(!isset($params['-dbname'])){
		if(isset($CONFIG['dbname_sqlite'])){
			$params['-dbname']=$CONFIG['dbname_sqlite'];
			$params['-dbname_source']="CONFIG dbname_sqlite";
		}
		elseif(isset($CONFIG['sqlite_dbname'])){
			$params['-dbname']=$CONFIG['sqlite_dbname'];
			$params['-dbname_source']="CONFIG sqlite_dbname";
		}
		elseif(isset($CONFIG['dbname'])){
			$params['-dbname']=$CONFIG['dbname'];
			$params['-dbname_source']="CONFIG dbname";
		}
		else{return 'sqliteParseConnectParams Error: No dbname set'.printValue($CONFIG);}
	}
	else{
		$params['-dbname_source']="passed in";
	}
	//readonly
	if(!isset($params['-sqlite_readonly']) && isset($CONFIG['sqlite_readonly'])){
		$params['-readonly']=$CONFIG['sqlite_readonly'];
	}
	//dbmode
	if(!isset($params['-dbmode'])){
		if(isset($CONFIG['dbmode_sqlite'])){
			$params['-dbmode']=$CONFIG['dbmode_sqlite'];
			$params['-dbmode_source']="CONFIG dbname_sqlite";
		}
		elseif(isset($CONFIG['sqlite_dbmode'])){
			$params['-dbmode']=$CONFIG['sqlite_dbmode'];
			$params['-dbmode_source']="CONFIG sqlite_dbname";
		}
	}
	else{
		$params['-dbmode_source']="passed in";
	}
	return $params;
}
//---------- begin function sqliteAttachDatabases ----------
/**
* @describe attaches other sqlite files to an open connection so a single query can join across files.
*	Called by sqliteDBConnect when the <database> tag has an attach attribute. Every db* call reconnects
*	(database.php resets $dbh_sqlite), so an ATTACH run from page code would not survive to the next query -
*	this is why attaching happens at connect time.
*	Attached files are opened READ-ONLY: on a readonly="1" connection they inherit read-only; otherwise they are
*	attached with a file: URI ?mode=ro when the sqlite library supports URI filenames. If it does not, the file is
*	attached normally and a debugValue warning says so - add readonly="1" to the tag to guarantee read-only.
*	A file that is missing or fails to attach is skipped with a debugValue note (the connection still works;
*	queries that use that alias fail with "no such table").
* @param dbh SQLite3 - the open connection
* @param attach string - "alias=/path/file.sqlite" pairs separated by comma or semicolon. Alias: letters, digits, underscore.
* @param readonly boolean - true when the main connection was opened read-only
* @return integer number of files attached
* @usage
*	<database name="earnings" dbtype="sqlite" dbname="/var/www/sqlitedbs/earnings.sqlite" readonly="1"
*		attach="dg=/var/www/sqlitedbs/dumpgov/dumpgov.sqlite" />
*	dbQueryResults('earnings',"SELECT e.*, g.govid_1 FROM earnings e JOIN dg.dumpgov g ON g.dist_id=e.dist_id");
*/
function sqliteAttachDatabases($dbh,$attach,$readonly=false){
	$attached=0;
	$pairs=preg_split('/[,;]+/',trim((string)$attach),-1,PREG_SPLIT_NO_EMPTY);
	if(!count($pairs)){return 0;}
	//URI filenames (file:...?mode=ro) only work when the library was built with them enabled
	$uri_ok=false;
	if(!$readonly){
		try{
			$opts=@$dbh->query("PRAGMA compile_options");
			if($opts){
				while($row=$opts->fetchArray(SQLITE3_NUM)){
					if(stripos((string)$row[0],'USE_URI=1')!==false){$uri_ok=true;break;}
				}
			}
		}
		catch(Throwable $e){$uri_ok=false;}
	}
	foreach($pairs as $pair){
		$parts=explode('=',$pair,2);
		$alias=trim($parts[0]);
		$path=isset($parts[1])?trim($parts[1]):'';
		if(!preg_match('/^[a-z_][a-z0-9_]*$/i',$alias) || in_array(strtolower($alias),array('main','temp'))){
			debugValue("sqliteAttachDatabases: invalid alias '{$alias}' (letters, digits, underscore; not main/temp)");
			continue;
		}
		if(!strlen($path) || !is_file($path)){
			debugValue("sqliteAttachDatabases: file for alias {$alias} not found: {$path}");
			continue;
		}
		if($readonly){
			$target=$path;
		}
		elseif($uri_ok){
			//percent-encode the characters that mean something inside a URI
			$target='file:'.str_replace(array('%','?','#'),array('%25','%3f','%23'),$path).'?mode=ro';
		}
		else{
			$target=$path;
			//only worth saying when the web user really could write the file (a file it cannot write is read-only anyway),
			//and only once per request - every db* call reconnects, so this would otherwise repeat on every query
			static $sqliteAttachWarned=array();
			if(is_writable($path) && !isset($sqliteAttachWarned[$path])){
				$sqliteAttachWarned[$path]=1;
				debugValue("sqliteAttachDatabases: sqlite has no URI support and {$path} is writable, so {$alias} is attached read-write - add readonly=\"1\" to the database tag if nothing writes to it");
			}
		}
		try{
			$ok=@$dbh->exec("ATTACH DATABASE '".SQLite3::escapeString($target)."' AS {$alias}");
		}
		catch(Throwable $e){
			$ok=false;
			debugValue("sqliteAttachDatabases: attach {$alias} failed: ".$e->getMessage());
		}
		if($ok){$attached++;}
		elseif(!isset($e)){
			debugValue("sqliteAttachDatabases: attach {$alias} failed: ".$dbh->lastErrorMsg());
		}
		unset($e);
	}
	return $attached;
}
//---------- begin function sqliteDBConnect ----------
/**
* @describe connects to a SQLITE database and returns the handle resource
* @param $param array - These can also be set in the CONFIG file with dbname_sqlite,dbuser_sqlite, and dbpass_sqlite
* 	[-dbname] - name of ODBC connection
*   [-single] - if you pass in -single it will connect using sqlite_connect instead of sqlite_pconnect and return the connection
* @return $dbh_sqlite resource - returns the sqlite connection resource
* @usage $dbh_sqlite=sqliteDBConnect($params);
* @usage  example of using -single
*
	$conn=sqliteDBConnect(array('-single'=>1));
	sqlite_autocommit($conn, FALSE);

	sqlite_exec($conn, $query1);
	sqlite_exec($conn, $query2);

	if (!sqlite_error()){
		sqlite_commit($conn);
	}
	else{
		sqlite_rollback($conn);
	}
	sqlite_close($conn);
*
*/
function sqliteDBConnect($params=array()){
	global $CONFIG;
	if(!is_array($params)){
		//bug #91: dbExecuteSQL passes its $return_error flag (int) into this slot - treat any non-array other than 'single' as no params
		$params=($params==='single')?array('-single'=>1):array();
	}
	$params=sqliteParseConnectParams($params);
	if(!isset($params['-dbname'])){
		$CONFIG['sqlite_error']="dbname not set";
		debugValue("sqliteDBConnect error: no dbname set".printValue(commonScrubDBParams($params)));
		return null;
	}
	if(!isset($params['-mode'])){$params['-mode']=0666;}
	//echo printValue($params).printValue($_SERVER);exit;
	//check to see if the sqlite database is available. Find it if possible
	if(!file_exists($params['-dbname'])){
		$CONFIG['sqlite_error']="dbname does not exist";
		$cfiles=array(
			realpath("{$_SERVER['DOCUMENT_ROOT']}{$params['-dbname']}"),
			realpath("{$_SERVER['DOCUMENT_ROOT']}../{$params['-dbname']}"),
			realpath("{$_SERVER['DOCUMENT_ROOT']}../../{$params['-dbname']}"),
			realpath("{$_SERVER['DOCUMENT_ROOT']}/{$params['-dbname']}"),
			realpath("{$_SERVER['DOCUMENT_ROOT']}/../{$params['-dbname']}"),
			realpath("{$_SERVER['DOCUMENT_ROOT']}/../../{$params['-dbname']}"),
			realpath("../{$params['-dbname']}")
		);
		foreach($cfiles as $cfile){
			if(file_exists($cfile)){
				$params['-dbname']=$cfile;
			}
		}
		//echo printValue($cfiles).printValue($params);exit;
	}
	$CONFIG['sqlite_dbname_realpath']=$params['-dbname'];
	//echo printValue($params);exit;
	global $dbh_sqlite;
	if($dbh_sqlite){return $dbh_sqlite;}
	try{
		if(isset($params['-readonly']) && $params['-readonly']==1){
			$dbh_sqlite = new SQLite3($params['-dbname'],SQLITE3_OPEN_READONLY);
		}
		else{
			$dbh_sqlite = new SQLite3($params['-dbname'],SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);	
		}
		
		$dbh_sqlite->busyTimeout(5000);
		//register some PHP functions so we can use them in queries
		if(!$dbh_sqlite->createFunction("config_value", "configValue", 1)){
			debugValue("unable to create config_value function");
		}
		if(!$dbh_sqlite->createFunction("user_value", function($field){return function_exists('userValue')?userValue($field):null;}, 1)){
			debugValue("unable to create user_value function");
		}
		if(!$dbh_sqlite->createFunction("is_user", function(){return function_exists('isUser') && isUser()?1:0;}, 0)){
			debugValue("unable to create is_user function");
		}
		if(!$dbh_sqlite->createFunction("is_admin", function(){return function_exists('isAdmin') && isAdmin()?1:0;}, 0)){
			debugValue("unable to create is_admin function");
		}
		if(!$dbh_sqlite->createFunction("verbose_size", "verboseSize", -1)){
			debugValue("unable to create verbose_size function");
		}
		if(!$dbh_sqlite->createFunction("verbose_time", "verboseTime", -1)){
			debugValue("unable to create verbose_time function");
		}
		if(!$dbh_sqlite->createFunction("verbose_number", "verboseNumber", -1)){
			debugValue("unable to create verbose_number function");
		}
		if(!$dbh_sqlite->createFunction("format_phone", "commonFormatPhone", 1)){
			debugValue("unable to create format_phone function");
		}
		if(!$dbh_sqlite->createFunction("string_contains", "stringContains", 2)){
			debugValue("unable to create string_contains function");
		}
		if(!$dbh_sqlite->createFunction("php_version", "phpversion")){
			debugValue("unable to create php_version function");
		}

		// WAL mode has better control over concurrency.
		// Source: https://www.sqlite.org/wal.html
		//(skipped on readonly connections: switching to WAL is a write, so it can only fail there)
		if(!isset($params['-readonly']) || $params['-readonly']!=1){
			$dbh_sqlite->exec('PRAGMA journal_mode = wal;');
		}
		//attach other sqlite files so one query can join across them (config.xml: attach="alias=/path/file.sqlite,alias2=/path/two.sqlite")
		if(isset($params['-attach']) && strlen(trim($params['-attach']))){
			sqliteAttachDatabases($dbh_sqlite,$params['-attach'],isset($params['-readonly']) && $params['-readonly']==1);
		}
		return $dbh_sqlite;
	}
	catch (Exception $e) {
		$err=$e->getMessage();
		$CONFIG['sqlite_error']=$err;
		debugValue("sqliteDBConnect exception - {$err}");
		return null;

	}
}
//---------- begin function sqliteGetDBVersion ----------
/**
* @describe returns the version of the sqlite library
* @return string
* @usage $version=sqliteGetDBVersion();
*/
function sqliteGetDBVersion(){
	$v=SQLite3::version();
	return $v['versionString'];
}
//---------- begin function sqliteTranslateDataType ----------
/**
* @describe turns a WaSQL data type into one for sqlite. Lengths and date types are kept: sqlite does not
*	enforce them, but getDBFieldInfo reports them, and forms use that
* @param str string
* @return string
* @usage $type=sqliteTranslateDataType('tinyint(1)'); //integer
*/
function sqliteTranslateDataType($str){
	$str=trim((string)$str);
	if(!preg_match('/^([a-z0-9_]+)\s*(\([^\)]*\))?(.*)$/is',$str,$m)){return $str;}
	$len=$m[2];
	switch(strtolower($m[1])){
		case 'int':
		case 'integer':
		case 'tinyint':
		case 'smallint':
		case 'mediumint':
		case 'bigint':
			$type='integer';
		break;
		case 'tinytext':
		case 'smalltext':
		case 'mediumtext':
		case 'longtext':
		case 'clob':
			$type='text';
		break;
		case 'float':
		case 'double':
			$type='real';
		break;
		default:
			$type=strtolower($m[1]).$len;
		break;
	}
	return $type.$m[3];
}
//---------- begin function sqliteIsDBTable ----------
/**
* @describe returns true if table exists
* @param $tablename string - table name
* @param $schema string - schema name
* @param $params array - These can also be set in the CONFIG file with dbname_sqlite,dbuser_sqlite, and dbpass_sqlite
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* @return boolean returns true if table exists
* @usage if(sqliteIsDBTable('abc')){...}
*/
function sqliteIsDBTable($table,$params=array()){
	if(!strlen($table)){
		echo "sqliteIsDBTable error: No table";
		return null;
	}
	$table=strtolower($table);
	$parts=preg_split('/\./',$table,2);
	if(count($parts)==2){
		// Validate schema and table names
		if(!preg_match('/^[a-zA-Z0-9_]+$/', $parts[0]) || !preg_match('/^[a-zA-Z0-9_]+$/', $parts[1])){
			return false;
		}
		// Escape single quotes for SQL string literal
		$escaped_table = str_replace("'", "''", $parts[1]);
		$safe_schema = sqliteQuoteIdentifier($parts[0]);
		$query="SELECT name FROM {$safe_schema}.sqlite_master WHERE type='table' and name = '{$escaped_table}'";
		$table=$parts[1];
	}
	else{
		// Validate table name
		if(!preg_match('/^[a-zA-Z0-9_]+$/', $table)){
			return false;
		}
		// Escape single quotes for SQL string literal
		$escaped_table = str_replace("'", "''", $table);
		$query="SELECT name FROM sqlite_master WHERE type='table' and name = '{$escaped_table}'";
	}
	$recs=sqliteQueryResults($query);
	if(isset($recs[0]['name'])){return true;}
	return false;
}
//---------- begin function sqliteClearConnection ----------
/**
* @describe clears the sqlite database connection
* @return boolean returns true if query succeeded
* @usage $ok=sqliteClearConnection();
*/
function sqliteClearConnection(){
	global $dbh_sqlite;
	$dbh_sqlite=null;
	return true;
}
//---------- begin function sqliteExecuteSQL ----------
/**
* @describe executes a query and returns without parsing the results
* @param $query string - query to execute
* @param $params array - These can also be set in the CONFIG file with dbname_sqlite,dbuser_sqlite, and dbpass_sqlite
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* @return boolean returns true if query succeeded
* @usage $ok=sqliteExecuteSQL("truncate table abc");
*/
function sqliteExecuteSQL($query,$params=array()){
	global $DATABASE;
	$DATABASE['_lastquery']=array(
		'start'=>microtime(true),
		'stop'=>0,
		'time'=>0,
		'error'=>'',
		'query'=>$query,
		'function'=>'sqliteExecuteSQL'
	);
	$dbh_sqlite=sqliteDBConnect($params);
	//enable exceptions
	$dbh_sqlite->enableExceptions(true);
	try{
		$result=$dbh_sqlite->exec($query);
		$DATABASE['_lastquery']['stop']=microtime(true);
		$DATABASE['_lastquery']['time']=$DATABASE['_lastquery']['stop']-$DATABASE['_lastquery']['start'];
		return 1;
	}
	catch (Exception $e) {
		$DATABASE['_lastquery']['error']='connect failed: '.$e->getMessage();
		debugValue($DATABASE['_lastquery']);
		return 0;
	}
	$DATABASE['_lastquery']['stop']=microtime(true);
	$DATABASE['_lastquery']['time']=$DATABASE['_lastquery']['stop']-$DATABASE['_lastquery']['start'];
	return 1;
}
//---------- begin function sqliteAddDBRecord ----------
/**
* @describe adds a records from params passed in.
*  if cdate, and cuser exists as fields then they are populated with the create date and create username
* @param $params array - These can also be set in the CONFIG file with dbname_sqlite,dbuser_sqlite, and dbpass_sqlite
*   -table - name of the table to add to
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* 	other field=>value pairs to add to the record
* @return integer returns the autoincriment key
* @usage $id=sqliteAddDBRecord(array('-table'=>'abc','name'=>'bob','age'=>25));
*/
function sqliteAddDBRecord($params){
	//echo "sqliteAddDBRecord".printValue($params);exit;
	global $USER;
	if(!isset($params['-table'])){return 'sqliteAddRecord error: No table specified.';}
	$fields=sqliteGetDBFieldInfo($params['-table']);
	$opts=array();
	if(isset($fields['cdate'])){
		$params['cdate']=strtoupper(date('d-M-Y  H:i:s'));
	}
	elseif(isset($fields['_cdate'])){
		$params['_cdate']=strtoupper(date('d-M-Y  H:i:s'));
	}
	if(isset($fields['cuser'])){
		$params['cuser']=isset($USER['username'])?$USER['username']:0;
		
	}
	elseif(isset($fields['_cuser'])){
		$params['_cuser']=isset($USER['username'])?$USER['username']:0;
	}
	// Validate and quote table name
	$safe_table = sqliteQuoteIdentifier($params['-table']);
	if($safe_table === false){
		debugValue(array("sqliteAddDBRecord Error","Invalid table name"));
		return;
	}

	$binds=array();
	$vals=array();
	$flds=array();
	$safe_flds=array();
	foreach($params as $k=>$v){
		$k=strtolower($k);
		if(!isset($fields[$k])){continue;}

		// Validate and quote field name
		$safe_field = sqliteQuoteIdentifier($k);
		if($safe_field === false){
			debugValue(array("sqliteAddDBRecord Error","Invalid field name: {$k}"));
			continue;
		}

		$vals[]=$v;
		$flds[]=$k;
		$safe_flds[]=$safe_field;
        $binds[]='?';
	}
	if(!count($flds)){
		$e="No fields";
		debugValue(array("sqliteAddDBRecord Error",$e));
    	return;
	}
	$fldstr=implode(', ',$safe_flds);
	$bindstr=implode(',',$binds);

    $query=<<<ENDOFQUERY
		INSERT INTO {$safe_table}
			({$fldstr})
		VALUES
			({$bindstr})
ENDOFQUERY;
	$dbh_sqlite=sqliteDBConnect($params);
	if(!$dbh_sqlite){
		$err=array(
			'msg'=>"sqliteAddDBRecord error",
			'error'	=> $dbh_sqlite->lastErrorMsg(),
			'query'	=> $query
		);
    	debugValue(array("sqliteAddDBRecord Connect Error",$err));
    	return;
	}
	//enable exceptions
	$dbh_sqlite->enableExceptions(true);
	try{
		$stmt=$dbh_sqlite->prepare($query);
		foreach($vals as $i=>$v){
			$fld=$flds[$i];
			$x=$i+1;
			//echo "{$x}::{$v}::{$fields[$fld]['type']}<br>".PHP_EOL;
			switch(strtolower($fields[$fld]['type'])){
				case 'integer':
					$stmt->bindParam($x,$vals[$i],SQLITE3_INTEGER);
				break;
				case 'float':
					$stmt->bindParam($x,$vals[$i],SQLITE3_FLOAT);
				break;
				case 'blob':
					$stmt->bindParam($x,$vals[$i],SQLITE3_BLOB);
				break;
				case 'null':
					$stmt->bindParam($x,$vals[$i],SQLITE3_NULL);
				break;
				default:
					$stmt->bindParam($x,$vals[$i],SQLITE3_TEXT);
				break;
			}
		}
		$results=$stmt->execute();
		return $dbh_sqlite->lastInsertRowID();;
	}
	catch (Exception $e) {
		$msg=$e->getMessage();
		debugValue(array(
			'function'=>'sqliteAddDBRecord',
			'message'=>'query failed',
			'error'=>$msg,
			'query'=>$query,
			'params'=>$params
		));
		return null;
	}
	return 0;
}
//---------- begin function sqliteEditDBRecord ----------
/**
* @describe edits a record from params passed in based on where.
*  if edate, and euser exists as fields then they are populated with the edit date and edit username
* @param $params array - These can also be set in the CONFIG file with dbname_sqlite,dbuser_sqlite, and dbpass_sqlite
*   -table - name of the table to add to
*   -where - filter criteria
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* 	other field=>value pairs to edit
* @return boolean returns true on success
* @usage $id=sqliteEditDBRecord(array('-table'=>'abc','-where'=>"id=3",'name'=>'bob','age'=>25));
*/
function sqliteEditDBRecord($params,$id=0,$opts=array()){
	//check for function overload: editDBRecord(table,id,opts());
	if(!is_array($params) && strlen($params) && isNum($id) && $id > 0 && is_array($opts) && count($opts)){
		$opts['-table']=$params;
		$opts['-where']="_id={$id}";
		$params=$opts;
	}
	if(!isset($params['-table'])){return 'sqliteEditDBRecord error: No table specified.';}
	if(!isset($params['-where'])){return 'sqliteEditDBRecord error: No where specified.';}
	global $USER;
	$fields=sqliteGetDBFieldInfo($params['-table']);
	$opts=array();
	if(isset($fields['edate'])){
		$params['edate']=strtoupper(date('Y-M-d H:i:s'));
	}
	elseif(isset($fields['_edate'])){
		$params['_edate']=strtoupper(date('Y-M-d H:i:s'));
	}
	if(isset($fields['euser'])){
		$params['euser']=$USER['username'];
	}
	elseif(isset($fields['_euser'])){
		$params['_euser']=$USER['username'];
	}

	// Validate and quote table name
	$safe_table = sqliteQuoteIdentifier($params['-table']);
	if($safe_table === false){
		debugValue(array("sqliteEditDBRecord Error","Invalid table name"));
		return;
	}

	$updates=array();
	$vals=array();
	$flds=array();
	foreach($params as $k=>$v){
		$k=strtolower($k);
		if(!isset($fields[$k])){continue;}

		// Validate and quote field name
		$safe_field = sqliteQuoteIdentifier($k);
		if($safe_field === false){
			debugValue(array("sqliteEditDBRecord Error","Invalid field name: {$k}"));
			continue;
		}

		$vals[]=$v;
		$flds[]=$k;
        $updates[]="{$safe_field}=?";
	}
	if(!count($flds)){
		$e="No fields";
		debugValue(array("sqliteEditDBRecord Error",$e));
    	return;
	}
	$updatestr=implode(', ',$updates);
    $query=<<<ENDOFQUERY
		UPDATE {$safe_table}
		SET {$updatestr}
		WHERE {$params['-where']}
ENDOFQUERY;
	$dbh_sqlite=sqliteDBConnect($params);
	if(!$dbh_sqlite){
    	$err=array(
			'msg'=>"sqliteEditDBRecord error",
			'error'	=> $dbh_sqlite->lastErrorMsg(),
			'query'	=> $query
		);
    	debugValue(array("sqliteEditDBRecord Connect Error",$err));
    	return;
	}
	//enable exceptions
	$dbh_sqlite->enableExceptions(true);
	try{
		$stmt=$dbh_sqlite->prepare($query);
		foreach($vals as $i=>$v){
			$fld=$flds[$i];
			$x=$i+1;
			//echo "{$x}::{$v}::{$fields[$fld]['type']}<br>".PHP_EOL;
			switch(strtolower($fields[$fld]['type'])){
				case 'integer':
					$stmt->bindParam($x,$vals[$i],SQLITE3_INTEGER);
				break;
				case 'float':
					$stmt->bindParam($x,$vals[$i],SQLITE3_FLOAT);
				break;
				case 'blob':
					$stmt->bindParam($x,$vals[$i],SQLITE3_BLOB);
				break;
				case 'null':
					$stmt->bindParam($x,$vals[$i],SQLITE3_NULL);
				break;
				default:
					$stmt->bindParam($x,$vals[$i],SQLITE3_TEXT);
				break;
			}
		}
		$results=$stmt->execute();
		if($results){
			$results->finalize();
		}
		else{
			$err=$dbh_sqlite->lastErrorMsg();
			if(strtolower($err) != 'not an error'){
				debugValue("sqliteEditDBRecord execute error: {$err}");
			}
			else{
				debugValue("sqliteEditDBRecord execute error: unknown reason");
			}
		}
		return 1;
	}
	catch (Exception $e) {
		$msg=$e->getMessage();
		debugValue(array(
			'function'=>'sqliteEditDBRecord',
			'message'=>'query failed',
			'error'=>$msg,
			'query'=>$query,
			'params'=>$params
		));
		return null;
	}
	return 0;
}
//---------- begin function sqliteGetDBTables ----------
/**
* @describe returns an array of tables
* @param $params array - These can also be set in the CONFIG file with dbname_sqlite,dbuser_sqlite, and dbpass_sqlite
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* @return array returns array of table names
* @usage $tables=sqliteGetDBTables();
*/
function sqliteGetDBTables($params=array()){
	$tables=array();
	$query=<<<ENDOFQUERY
	SELECT 
	    name
	FROM 
	    sqlite_master 
	WHERE 
	    type ='table' AND 
	    name NOT LIKE 'sqlite_%'
	ORDER BY name
ENDOFQUERY;
	if(isset($params['-queryonly'])){
		return $query;
	}
	$recs=sqliteQueryResults($query);
	//echo $query.printValue($recs);exit;
	foreach($recs as $rec){
		$tables[]=strtolower($rec['name']);
	}
	return $tables;
}
//---------- begin function sqliteGetDBFields ----------
/**
* @describe returns the field names of a table, sorted. Internal fields (leading underscore) are left out unless $allfields is true
* @param table string - table name, with or without a schema prefix
* @param allfields boolean - if true returns internal fields also - defaults to false
* @return array
* @usage $fields=sqliteGetDBFields('notes');
*/
function sqliteGetDBFields($table='',$allfields=0){
	$finfo=sqliteGetDBFieldInfo($table);
	if(!is_array($finfo)){return array();}
	$fields=array();
	foreach(array_keys($finfo) as $name){
		if(!$allfields && preg_match('/^\_/',$name)){continue;}
		$fields[]=$name;
	}
	sort($fields);
	return $fields;
}
//---------- begin function sqliteGetDBFieldInfo ----------
/**
* @describe returns an array of field info. fieldname is the key, Each field returns name,type,scale, precision, length, num are
* @param $params array - These can also be set in the CONFIG file with dbname_sqlite,dbuser_sqlite, and dbpass_sqlite
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
*	[-getmeta] - boolean - if true returns info in _fielddata table for these fields - defaults to false
*	[-field] - if this has a value return only this field - defaults to blank
*	[-force] - clear cache and refetch info
* @return boolean returns true on success
* @usage $fieldinfo=sqliteGetDBFieldInfo('abcschema.abc');
*/
function sqliteGetDBFieldInfo($tablename,$params=array()){
	if(!strlen(trim($tablename))){return;}
	global $sqliteGetDBFieldInfoCache;
	//two databases can have a table with the same name
	global $CONFIG;
	$key=(isset($CONFIG['db'])?$CONFIG['db']:'').':'.$tablename.encodeCRC(json_encode($params));
	//clear cache?
	if(isset($params['-force']) && $params['-force'] && $sqliteGetDBFieldInfoCache[$key]){
		unset($sqliteGetDBFieldInfoCache[$key]);
	}
	//check cache
	if(isset($sqliteGetDBFieldInfoCache[$key])){return $sqliteGetDBFieldInfoCache[$key];}
	//echo "sqliteGetDBFieldInfo:{$key}({$tablename})".printValue($params).PHP_EOL;
	//check for dbname.tablename
	$parts=preg_split('/\./',$tablename,2);
	if(count($parts)==2){
		$query="PRAGMA {$parts[0]}.table_info({$parts[1]})";	
	}
	else{
		$query="PRAGMA table_info({$tablename})";
	}
	$recs=array();
	//echo "{$query}<br><br>".PHP_EOL;
	$xrecs=sqliteQueryResults($query);
	foreach($xrecs as $rec){
		$name=strtolower($rec['name']);
		$recs[$name]=array(
			'table'=>$tablename,
			'_dbtable'=>$tablename,
			'name'=>$rec['name'],
			'_dbfield'=>strtolower($rec['name']),
			'_dbtype'=>$rec['type'],
			'_dbdefault'=>$rec['dflt_value'],
			'_dbnull'=>$rec['notnull']==0?'NO':'YES',
			'_dbprimarykey'=>$rec['pk']==0?'NO':'YES'
		);
		$recs[$name]['type']=$recs[$name]['_dbtype'];
		$recs[$name]['_dbtype_ex']=strtolower($recs[$name]['_dbtype']);
	}
	//echo printValue($recs);exit;
	if(isset($params['-getmeta']) && $params['-getmeta']){
		//Get a list of the metadata for this table
		$metaopts=array('-table'=>"_fielddata",'-notimestamp'=>1,'tablename'=>$tablename);
		if(isset($params['-field']) && strlen($params['-field'])){
			$metaopts['fieldname']=$params['-field'];
		}
		if(count($parts)==2){
			$metaopts['-table']="{$parts[0]}._fielddata";
			$metaopts['tablename']=$parts[1];
		}
		$meta_recs=sqliteGetDBRecords($metaopts);
		if(is_array($meta_recs)){
			foreach($meta_recs as $meta_rec){
				$name=$meta_rec['fieldname'];
				if(!isset($recs[$name]['_dbtype'])){continue;}
				foreach($meta_rec as $key=>$val){
					if(preg_match('/^\_/',$key)){continue;}
					$recs[$name][$key]=$val;
				}
        	}
    	}
	}
	$sqliteGetDBFieldInfoCache[$key]=$recs;
	return $recs;
}
//---------- begin function sqliteGetDBCount--------------------
/**
* @describe returns a record count based on params
* @param params array - requires either -list or -table or a raw query instead of params
*	-table string - table name.  Use this with other field/value params to filter the results
* @return array
* @usage $cnt=sqliteGetDBCount(array('-table'=>'states'));
*/
function sqliteGetDBCount($params=array()){
	if(!isset($params['-table'])){return null;}
	$params['-fields']="count(*) as cnt";
	unset($params['-order']);
	unset($params['-limit']);
	unset($params['-offset']);
	$params['-queryonly']=1;
	$query=sqliteGetDBRecords($params);
	if(!stringContains($query,'where')){
		// Validate table name for sqlite_stat1 query
		if(!preg_match('/^[a-zA-Z0-9_\.]+$/', $params['-table'])){
			return 0;
		}
		// Escape single quotes for SQL string literal
		$escaped_table = str_replace("'", "''", $params['-table']);
	 	$query1="SELECT tbl,stat FROM sqlite_stat1 where tbl='{$escaped_table}' limit 1";
	 	$recs=sqliteQueryResults($query1);
	 	//echo "HERE".$query.printValue($recs);
	 	if(isset($recs[0]['stat']) && strlen($recs[0]['stat'])){
	 		$parts=preg_split('/\ /',$recs[0]['stat'],2);
	 		if((int)$parts[0] > 0){ return (int)$parts[0]; }
	 	}
	}
	//echo "HERE".$query.printValue($params);
	$recs=sqliteQueryResults($query);
	//echo "HERE2".$query.printValue($recs);exit;
	//if($params['-table']=='states'){echo $query.printValue($recs);exit;}
	if(!isset($recs[0]['cnt'])){
		debugValue($recs);
		return 0;
	}
	return $recs[0]['cnt'];
}
//---------- begin function sqliteListDBDatatypes ----
/**
* @describe returns the data types for sqlite
* @return string
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function sqliteListDBDatatypes(){
	//default to 
	return <<<ENDOFDATATYPES
<div class="w_bold w_blue w_padtop">Text Types</div>
<div class="w_padleft">TEXT - a text string, stored using the database encoding (UTF-8, UTF-16BE or UTF-16LE)</div>

<div class="w_bold w_blue w_padtop">Number Types</div>
<div class="w_padleft">INTEGER - signed integer, stored in 1, 2, 3, 4, 6, or 8 bytes depending on the magnitude of the value.</div>
<div class="w_padleft">NUMERIC - may contain values using all five storage classes.</div>
<div class="w_padleft">REAL( , ) - a floating point value, stored as an 8-byte IEEE floating point number.</div>

<div class="w_bold w_blue w_padtop">Other Types</div>
<div class="w_padleft">BLOB -  a blob of data, stored exactly as it was input.</div>
ENDOFDATATYPES;
}
//---------- begin function sqliteTruncateDBTable ----------
/**
* @describe truncates the specified table
* @param $table mixed - the table to truncate or and array of tables to truncate
* @return boolean integer
* @usage $cnt=sqliteTruncateDBTable('test');
*/
function sqliteTruncateDBTable($table){
	if(is_array($table)){$tables=$table;}
	else{$tables=array($table);}
	foreach($tables as $table){
		if(!sqliteIsDBTable($table)){return "No such table: {$table}.";}

		// Validate and quote table name
		$safe_table = sqliteQuoteIdentifier($table);
		if($safe_table === false){
			return "sqliteTruncateDBTable Error: Invalid table name: {$table}";
		}

		$result=sqliteExecuteSQL("DELETE FROM {$safe_table}");
		if(isset($result['error'])){
			return $result['error'];
	        }
	    }
    return 1;
}
//---------- begin function sqliteQueryResults ----------
/**
* @describe returns the records of a query
* @param $params array - These can also be set in the CONFIG file with dbname_sqlite,dbuser_sqlite, and dbpass_sqlite
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* 	[-filename] - if you pass in a filename then it will write the results to the csv filename you passed in
* @return $recs array
* @usage $recs=sqliteQueryResults('select top 50 * from abcschema.abc');
*/
function sqliteQueryResults($query,$params=array()){
	//echo $query.'<br>';
	global $DATABASE;
	$DATABASE['_lastquery']=array(
		'start'=>microtime(true),
		'stop'=>0,
		'time'=>0,
		'error'=>'',
		'query'=>$query,
		'function'=>'sqliteQueryResults'
	);
	global $dbh_sqlite;
	if(!$dbh_sqlite){
		$dbh_sqlite=sqliteDBConnect($params);
	}
	if(!$dbh_sqlite){
		$DATABASE['_lastquery']['error']='connect error';
		debugValue($DATABASE['_lastquery']);
    	return array();
	}
	//enable exceptions
	$dbh_sqlite->enableExceptions(true);
	try{
		$results=$dbh_sqlite->query($query);
		if(!commonIsResourceOrObject($results)){
			$DATABASE['_lastquery']['error']='query error';
			debugValue($DATABASE['_lastquery']);
			return array();
		}
		//only call enumQueryResults if there are results:
		//reference: https://codeplea.com/php-sql-query-executing-twice
		if($results->numColumns()){
			$recs=sqliteEnumQueryResults($results,$params);	
		}
		else{
			$recs=array(array('result'=>'success'));
		}
		$DATABASE['_lastquery']['stop']=microtime(true);
		$DATABASE['_lastquery']['time']=$DATABASE['_lastquery']['stop']-$DATABASE['_lastquery']['start'];
		return $recs;
	}
	catch (Exception $e) {
		$DATABASE['_lastquery']['error']=$e->getMessage();
		debugValue($DATABASE['_lastquery']);
		return array();
	}
}
//---------- begin function sqliteEnumQueryResults ----------
/**
* @describe enumerates through the data from a pg_query call
* @exclude - used for internal user only
* @param data resource
* @return array
*	returns records
*/
function sqliteEnumQueryResults($data,$params=array()){
	global $sqliteStopProcess;
	if(!commonIsResourceOrObject($data)){return null;}
	$header=0;
	unset($fh);
	//write to file or return a recordset?
	if(isset($params['-filename'])){
		$starttime=microtime(true);
		if(isset($params['-append'])){
			//append
    		$fh = fopen($params['-filename'],"ab");
		}
		else{
			if(file_exists($params['-filename'])){unlink($params['-filename']);}
    		$fh = fopen($params['-filename'],"wb");
		}
    	if(!isset($fh) || !commonIsResourceOrObject($fh)){
			$data->finalize(); // Fixed: was odbc_free_result
			return 'sqliteQueryResults error: Failed to open '.$params['-filename'];
		}
		if(isset($params['-logfile'])){
			setFileContents($params['-logfile'],$query.PHP_EOL.PHP_EOL);
		}
		
	}
	else{$recs=array();}
	$i=0;
	$writefile=0;
	if(isset($fh) && commonIsResourceOrObject($fh)){
		$writefile=1;
	}
	while ($xrec = $data->fetchArray(SQLITE3_ASSOC)) {
		//check for sqliteStopProcess request
		if(isset($sqliteStopProcess) && $sqliteStopProcess==1){
			break;
		}
		$rec=array();
		foreach($xrec as $k=>$v){
			$k=strtolower($k);
			$rec[$k]=$v;
		}
    	if($writefile==1){
        	if($header==0){
            	$csv=arrays2CSV(array($rec));
            	$header=1;
            	//add UTF-8 byte order mark to the beginning of the csv
				$csv="\xEF\xBB\xBF".$csv;
			}
			else{
            	$csv=arrays2CSV(array($rec),array('-noheader'=>1));
			}
			$csv=preg_replace('/[\r\n]+$/','',$csv);
			fwrite($fh,$csv."\r\n");
			$i+=1;
			if(isset($params['-logfile']) && file_exists($params['-logfile']) && $i % 5000 == 0){
				appendFileContents($params['-logfile'],$i.PHP_EOL);
			}
			if(isset($params['-process'])){
				$ok=call_user_func($params['-process'],$rec);
			}
			continue;
		}
		elseif(isset($params['-process'])){
			$ok=call_user_func($params['-process'],$rec);
			$i++; // Fixed: was $x which was undefined
			continue;
		}
		elseif(isset($params['-index']) && isset($rec[$params['-index']])){
			$recs[$rec[$params['-index']]]=$rec;
		}
		else{
			$recs[]=$rec;
		}
	}
	$data->finalize();
	if($writefile==1){
		@fclose($fh);
		if(isset($params['-logfile']) && file_exists($params['-logfile'])){
			$elapsed=microtime(true)-$starttime;
			appendFileContents($params['-logfile'],"Line count:{$i}, Execute Time: ".verboseTime($elapsed).PHP_EOL);
		}
		return $i;
	}
	return $recs;
}
//---------- begin function sqliteGetDBRecord ----------
/**
* @describe retrieves a single record from DB based on params
* @param $params array
* 	-table 	  - table to query
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* @return array recordset
* @usage $rec=sqliteGetDBRecord(array('-table'=>'tesl));
*/
function sqliteGetDBRecord($params=array()){
	$recs=sqliteGetDBRecords($params);
	//echo "sqliteGetDBRecord".printValue($params).printValue($recs);
	if(isset($recs[0])){return $recs[0];}
	return null;
}
//---------- begin function sqliteGetDBRecords
/**
* @describe returns and array of records
* @param params array - requires either -table or a raw query instead of params
*	[-table] string - table name.  Use this with other field/value params to filter the results
*	[-limit] mixed - query record limit.  Defaults to CONFIG['paging'] if set in config.xml otherwise 25
*	[-offset] mixed - query offset limit
*	[-fields] mixed - fields to return
*	[-where] string - string to add to where clause
*	[-filter] string - string to add to where clause
*	[-host] - server to connect to
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* @return array - set of records
* @usage
*	sqliteGetDBRecords(array('-table'=>'notes'));
*	sqliteGetDBRecords("select * from myschema.mytable where ...");
*/
function sqliteGetDBRecords($params){
	global $USER;
	global $CONFIG;
	if(empty($params['-table']) && !is_array($params) && preg_match('/^(with|select|pragma)\ /is',trim($params))){
		//they just entered a query
		$query=$params;
		$params=array();
	}
	elseif(isset($params['-query'])){
		$query=$params['-query'];
		unset($params['-query']);
	}
	else{
		// Validate and quote table name
		$safe_table = sqliteQuoteIdentifier($params['-table']);
		if($safe_table === false){
			debugValue(array("sqliteGetDBRecords Error","Invalid table name"));
			return array();
		}

		//determine fields to return
		if(!empty($params['-fields'])){
			if(!is_array($params['-fields'])){;
				$params['-fields']=preg_split('/\,/',$params['-fields']);
				foreach($params['-fields'] as $i=>$field){
					$params['-fields'][$i]=trim($field);
				}
			}
			$params['-fields']=implode(',',$params['-fields']);
		}
		if(empty($params['-fields'])){$params['-fields']='*';}
		//echo printValue($params);
		$fields=sqliteGetDBFieldInfo($params['-table']);
		$ands=array();
		foreach($params as $k=>$v){
			$k=strtolower($k);
			if(!strlen(trim($v))){continue;}
			if(!isset($fields[$k])){continue;}

			// Validate and quote field name for upper() comparison
			$safe_field = sqliteQuoteIdentifier($k);
			if($safe_field === false){
				debugValue(array("sqliteGetDBRecords Error","Invalid field name: {$k}"));
				continue;
			}

			if(is_array($params[$k])){
	            $params[$k]=implode(':',$params[$k]);
			}
	        $params[$k]=str_replace("'","''",$params[$k]);
	        $v=strtoupper($params[$k]);
	        $ands[]="upper({$safe_field})='{$v}'";
		}
		//check for -where
		if(!empty($params['-where'])){
			$ands[]= "({$params['-where']})";
		}
		if(isset($params['-filter'])){
			$ands[]= "({$params['-filter']})";
		}
		$wherestr='';
		if(count($ands)){
			$wherestr='WHERE '.implode(' and ',$ands);
		}
	    $query="SELECT {$params['-fields']} FROM {$safe_table} {$wherestr}";
	    if(isset($params['-order'])){
	    	// Validate ORDER BY to prevent injection
	    	if(!preg_match('/^[a-zA-Z0-9_\.\,\s\(\)]+$/', $params['-order'])){
	    		debugValue(array("sqliteGetDBRecords Error","Invalid ORDER BY clause"));
	    		return array();
	    	}
    		$query .= " ORDER BY {$params['-order']}";
    	}
    	//offset and limit
    	if(!isset($params['-nolimit'])){
	    	$offset=isset($params['-offset'])?(int)$params['-offset']:0;
	    	$limit=25;
	    	if(!empty($params['-limit'])){$limit=(int)$params['-limit'];}
	    	elseif(!empty($CONFIG['paging'])){$limit=(int)$CONFIG['paging'];}
	    	$query .= " LIMIT {$limit} OFFSET {$offset}";
	    }
	}
	if(isset($params['-debug'])){return $query;}
	if(isset($params['-queryonly'])){return $query;}
	$recs=sqliteQueryResults($query,$params);
	//echo '<hr>'.$query.printValue($params).printValue($recs);
	return $recs;
}
//---------- begin function sqliteGetDBRecordsCount ----------
/**
* @describe retrieves records from DB based on params
* @param $params array
* 	-table 	  - table to query
* 	[-dbname] - name of ODBC connection
* 	[-dbuser] - username
* 	[-dbpass] - password
* @return array recordsets
* @usage $cnt=sqliteGetDBRecordsCount(array('-table'=>'tesl));
*/
function sqliteGetDBRecordsCount($params=array()){
	$params['-fields']='count(*) cnt';
	if(isset($params['-order'])){unset($params['-order']);}
	if(isset($params['-limit'])){unset($params['-limit']);}
	if(isset($params['-offset'])){unset($params['-offset']);}
	$recs=sqliteGetDBRecords($params);
	return $recs[0]['cnt'];
}
function sqliteNamedQueryList(){
	return array(
		array(
			'code'=>'tables',
			'icon'=>'icon-table',
			'name'=>'Tables'
		),
		array(
			'code'=>'views',
			'icon'=>'icon-table',
			'name'=>'Views'
		),
		array(
			'code'=>'indexes',
			'icon'=>'icon-marker',
			'name'=>'Indexes'
		),
		array(
			'code'=>'triggers',
			'icon'=>'icon-flow-branch',
			'name'=>'Triggers'
		),
		array(
			'code'=>'database_info',
			'icon'=>'icon-database',
			'name'=>'Database Info'
		)
	);
}
//---------- begin function sqliteNamedQuery ----------
/**
* @describe returns pre-build queries based on name - SQLite is a file-based, single-connection
*	embedded engine: no server process means no running-queries/sessions/table-locks, and no
*	stored functions/procedures exist to list. What IS queryable comes straight out of
*	sqlite_master (tables/views/indexes/triggers) and the pragma_*() table-valued functions
*	(database_info) - see sqliteGetDBTableIndexes() for the same sqlite_master+pragma_index_list
*	pattern used elsewhere in this file.
* @param name string
*	[tables]
*	[views]
*	[indexes]
*	[triggers]
*	[database_info]
* @return query string
*/
function sqliteNamedQuery($name,$str=''){
	$schema=sqliteGetDBSchema();
	switch(strtolower($name)){
		case 'tables':
			return <<<ENDOFQUERY
SELECT
    name as table_name
FROM
    sqlite_master
WHERE
    type ='table' AND
    name NOT LIKE 'sqlite_%'
ORDER BY name
ENDOFQUERY;
		break;
		case 'views':
			return <<<ENDOFQUERY
-- ----------------- Views --------------------------------
-- listopts:definition_options={"class":"w_pre w_smaller"}
-- ------------------ SQL -------------------------------
SELECT
	name,
	sql AS definition
FROM sqlite_master
WHERE
	type='view'
ORDER BY name
ENDOFQUERY;
		break;
		case 'indexes':
			return <<<ENDOFQUERY
-- ----------------- Indexes --------------------------------
-- listopts:is_unique_options={"checkmark":"1","checkmark_icon":"icon-mark w_blue"}
-- listopts:is_primary_options={"checkmark":"1","checkmark_icon":"icon-mark w_red"}
-- ------------------ SQL -------------------------------
SELECT
	m.tbl_name AS table_name,
	il.name AS name,
	ii.name AS column_name,
	CASE il.origin WHEN 'pk' THEN 1 ELSE 0 END AS is_primary,
	il.[unique] AS is_unique,
	il.seq AS seq_in_index
FROM sqlite_master AS m,
    pragma_index_list(m.name) AS il,
    pragma_index_info(il.name) AS ii
WHERE
	m.type = 'table'
ORDER BY 1,2,6
ENDOFQUERY;
		break;
		case 'triggers':
			return <<<ENDOFQUERY
-- ----------------- Triggers --------------------------------
-- listopts:definition_options={"class":"w_pre w_smaller"}
-- ------------------ SQL -------------------------------
SELECT
	name,
	tbl_name AS table_name,
	sql AS definition
FROM sqlite_master
WHERE
	type='trigger'
ORDER BY tbl_name,name
ENDOFQUERY;
		break;
		case 'database_info':
		case 'database':
		case 'info':
			return <<<ENDOFQUERY
-- ----------------- Database Info --------------------------------
-- listopts:value_options={"class":"align-right"}
-- ------------------ SQL -------------------------------
SELECT 'sqlite_version' AS name, sqlite_version() AS value
UNION ALL
SELECT 'database_file', file FROM pragma_database_list() WHERE name='main'
UNION ALL
SELECT 'page_size', (SELECT page_size FROM pragma_page_size())
UNION ALL
SELECT 'page_count', (SELECT page_count FROM pragma_page_count())
UNION ALL
SELECT 'database_size_mb', CAST(ROUND((SELECT page_size FROM pragma_page_size())*(SELECT page_count FROM pragma_page_count())/1024.0/1024.0,2) AS TEXT)
UNION ALL
SELECT 'freelist_count', (SELECT freelist_count FROM pragma_freelist_count())
UNION ALL
SELECT 'encoding', (SELECT encoding FROM pragma_encoding())
UNION ALL
SELECT 'journal_mode', (SELECT journal_mode FROM pragma_journal_mode())
UNION ALL
SELECT 'foreign_keys', (SELECT foreign_keys FROM pragma_foreign_keys())
ENDOFQUERY;
		break;
	}
}
