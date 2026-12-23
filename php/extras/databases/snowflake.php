<?php
global $dbh_snowflake;
/*
	ODBC Drivers for Snowflake
		https://sfc-repo.snowflakecomputing.com/odbc/index.html

	ODBC System Tables
		http://sapbw.optimieren.de/odbc/odbc/html/monitor_views.html

		Sequences:
		--select * from sequences where sequence_oid like '%1157363%'
		--select * from sequences where sequence_name like '%1157363%'
		--select table_name,column_name, column_id from table_columns where table_name ='SAP_FLASH_CARDS' and column_name='ID'
		SELECT BICOMMON."_SYS_SEQUENCE_1157363_#0_#".CURRVAL FROM DUMMY;

*/
//---------- begin function snowflakeAddDBFields--------------------
/**
* @describe adds fields to given table
* @param table string - name of table to alter
* @param params array - list of field/attributes to edit
* @return array - name,type,query,result for each field set
* @usage
*	$ok=snowflakeAddDBFields('comments',array('comment'=>"varchar(1000) NULL"));
*/
//---------- begin function snowflakeIsResourceOrObject--------------------
/**
* @describe returns true if $e is a resource OR an object.
*	Local clone of common.php's commonIsResourceOrObject so this extra does not
*	depend on the host site running a common.php new enough to define it.
* @param e mixed - element to check
* @return boolean - true if $e is a resource or an object
* @usage if(snowflakeIsResourceOrObject($dbh_snowflake)){...}
*/
function snowflakeIsResourceOrObject($e){
	return is_resource($e) || is_object($e);
}
//---------- begin function snowflakeAddDBFields--------------------
/**
* @describe adds fields to given table
* @param table string - name of table to alter
* @param params array - list of field/attributes to edit
* @return array - name,type,query,result for each field set
* @usage
*	$ok=snowflakeAddDBFields('comments',array('comment'=>"varchar(1000) NULL"));
*/
function snowflakeAddDBFields($table,$fields=array(),$maintain_order=1){
	$recs=array();
	foreach($fields as $name=>$type){
		$crec=array('name'=>$name,'type'=>$type);
		$fieldstr="{$name} {$type}";
		$crec['query']="ALTER TABLE {$table} ADD ({$fieldstr})";
		$crec['result']=snowflakeExecuteSQL($crec['query']);
		$recs[]=$crec;
	}
	return $recs;
}
//---------- begin function snowflakeDropDBFields--------------------
/**
* @describe drops fields to given table
* @param table string - name of table to alter
* @param params array - list of fields
* @return array - name,query,result for each field
* @usage
*	$ok=snowflakeDropDBFields('comments',array('comment','age'));
*/
function snowflakeDropDBFields($table,$fields=array()){
	$recs=array();
	foreach($fields as $name){
		$crec=array('name'=>$name);
		$crec['query']="ALTER TABLE {$table} DROP ({$name})";
		$crec['result']=snowflakeExecuteSQL($crec['query']);
		$recs[]=$crec;
	}
	return $recs;
}
//---------- begin function snowflakeAddDBRecords--------------------
/**
* @describe add multiple records into a table
* @param table string - tablename
* @param params array - 
*	[-recs] array - array of records to insert into specified table
*	[-csv] array - csv file of records to insert into specified table
* @return count int
* @usage $ok=snowflakeAddDBRecords('comments',array('-csv'=>$afile);
* @usage $ok=snowflakeAddDBRecords('comments',array('-recs'=>$recs);
*/
function snowflakeAddDBRecords($table='',$params=array()){
	if(!strlen($table)){
		return debugValue("snowflakeAddDBRecords Error: No Table");
	}
	if(!isset($params['-chunk'])){$params['-chunk']=1000;}
	$params['-table']=$table;
	//require either -recs or -csv
	if(!isset($params['-recs']) && !isset($params['-csv'])){
		return debugValue("snowflakeAddDBRecords Error: either -csv or -recs is required");
	}
	if(isset($params['-csv'])){
		if(!is_file($params['-csv'])){
			return debugValue("snowflakeAddDBRecords Error: no such file: {$params['-csv']}");
		}
		return processCSVLines($params['-csv'],'snowflakeAddDBRecordsProcess',$params);
	}
	elseif(isset($params['-recs'])){
		if(!is_array($params['-recs'])){
			return debugValue("snowflakeAddDBRecords Error: no recs");
		}
		elseif(!count($params['-recs'])){
			return debugValue("snowflakeAddDBRecords Error: no recs");
		}
		return snowflakeAddDBRecordsProcess($params['-recs'],$params);
	}
}
function snowflakeAddDBRecordsProcess($recs,$params=array()){
	if(!isset($params['-table'])){
		return debugValue("snowflakeAddDBRecordsProcess Error: no table"); 
	}
	$table=$params['-table'];
	$fieldinfo=snowflakeGetDBFieldInfo($table,1);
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
	$fields=array();
	foreach($recs as $i=>$rec){
		foreach($rec as $k=>$v){
			if(!isset($fieldinfo[$k])){continue;}
			if(!in_array($k,$fields)){$fields[]=$k;}
		}
	}
	$fieldstr=implode(',',$fields);
	$query="INSERT INTO {$table} ({$fieldstr}) VALUES ".PHP_EOL;
	$values=array();
	foreach($recs as $i=>$rec){
		foreach($rec as $k=>$v){
			if(!in_array($k,$fields)){
				unset($rec[$k]);
				continue;
			}
			if(!strlen($v)){
				$rec[$k]='NULL';
			}
			else{
				$v=snowflakeEscapeString($v);
				$rec[$k]="'{$v}'";
			}
		}
		$values[]='('.implode(',',array_values($rec)).')';
	}
	$query.=implode(','.PHP_EOL,$values);
	$ok=snowflakeExecuteSQL($query);
	if(isset($params['-debug'])){
		return printValue($ok).$query;
	}
	return count($values);
}
function snowflakeEscapeString($str){
	$str = str_replace("'","''",$str);
	return $str;
}
//---------- begin function snowflakeGetDBRecordById--------------------
/**
* @describe returns a single multi-dimensional record with said id in said table
* @param table string - tablename
* @param id integer - record ID of record
* @param relate boolean - defaults to true
* @param fields string - defaults to blank
* @return array
* @usage $rec=snowflakeGetDBRecordById('comments',7);
*/
function snowflakeGetDBRecordById($table='',$id=0,$relate=1,$fields=""){
	if(!strlen($table)){return "snowflakeGetDBRecordById Error: No Table";}
	if($id == 0){return "snowflakeGetDBRecordById Error: No ID";}
	$recopts=array('-table'=>$table,'_id'=>$id,'-limit'=>1);
	if($relate){$recopts['-relate']=1;}
	if(strlen($fields)){$recopts['-fields']=$fields;}
	$recs=snowflakeGetDBRecords($recopts);
	return isset($recs[0]) ? $recs[0] : array();
}
//---------- begin function snowflakeEditDBRecordById--------------------
/**
* @describe edits a record with said id in said table
* @param table string - tablename
* @param id mixed - record ID of record or a comma separated list of ids
* @param params array - field=>value pairs to edit in this record
* @return boolean
* @usage $ok=snowflakeEditDBRecordById('comments',7,array('name'=>'bob'));
*/
function snowflakeEditDBRecordById($table='',$id=0,$params=array()){
	if(!strlen($table)){
		return debugValue("snowflakeEditDBRecordById Error: No Table");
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
	if(!count($ids)){return debugValue("snowflakeEditDBRecordById Error: invalid ID(s)");}
	if(!is_array($params) || !count($params)){return debugValue("snowflakeEditDBRecordById Error: No params");}
	if(isset($params[0])){return debugValue("snowflakeEditDBRecordById Error: invalid params");}
	$idstr=implode(',',$ids);
	$params['-table']=$table;
	$params['-where']="_id in ({$idstr})";
	return snowflakeEditDBRecord($params);
}
//---------- begin function snowflakeDelDBRecordById--------------------
/**
* @describe deletes a record with said id in said table
* @param table string - tablename
* @param id mixed - record ID of record or a comma separated list of ids
* @return boolean
* @usage $ok=snowflakeDelDBRecordById('comments',7,array('name'=>'bob'));
*/
function snowflakeDelDBRecordById($table='',$id=0){
	if(!strlen($table)){
		return debugValue("snowflakeDelDBRecordById Error: No Table");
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
	if(!count($ids)){return debugValue("snowflakeDelDBRecordById Error: invalid ID(s)");}
	$idstr=implode(',',$ids);
	$params=array();
	$params['-table']=$table;
	$query="DELETE FROM {$table} WHERE _id in ({$idstr})";
	return snowflakeExecuteSQL($query,$params);
}
//---------- begin function snowflakeListRecords
/**
* @describe returns an html table of records from a snowflake database. refer to databaseListRecords
*/
function snowflakeListRecords($params=array()){
	$params['-database']='snowflake';
	return databaseListRecords($params);
}


//---------- begin function snowflakeCertFileCheck ----------
/**
* @describe verifies a private key / cert file exists and can be read by the web server user
* @param $path string - path to the key or cert file
* @return string - empty string if the file is usable, otherwise the reason it is not
* @exclude  - this function is for internal use and thus excluded from the manual
* @usage
*	$err=snowflakeCertFileCheck('/etc/wasql/certs/snowflake.p8');
*	if(strlen($err)){echo $err;}
*/
function snowflakeCertFileCheck($path){
	if(!commonStrlen($path)){return 'snowflake dbcert error: no path set';}
	if(!is_file($path)){return "snowflake dbcert error: file not found - {$path}";}
	if(!is_readable($path)){return "snowflake dbcert error: file is not readable by the web server user - {$path}";}
	return '';
}
//---------- begin function snowflakeMaskConnectParams ----------
/**
* @describe masks passwords in a connect params array so it is safe to log
* @param $params array
* @return array - the params with every secret replaced by asterisks
* @exclude  - this function is for internal use and thus excluded from the manual
* @usage $error=array("snowflakeDBConnect Error",$e,snowflakeMaskConnectParams($params));
*/
function snowflakeMaskConnectParams($params=array()){
	if(!is_array($params)){return $params;}
	foreach(array('-dbpass','-dbcertpass') as $k){
		if(isset($params[$k]) && commonStrlen($params[$k])){
			$params[$k]=preg_replace('/./','*',$params[$k]);
		}
	}
	//the built connect string carries the key passphrase too
	if(isset($params['-connect'])){
		$params['-connect']=preg_replace('/(PRIV_KEY_FILE_PWD|PWD|PASSWORD)\s*=[^;]*/i','$1=****',$params['-connect']);
	}
	return $params;
}
//---------- begin function snowflakeCertConnectString ----------
/**
* @describe builds an ODBC connect string for snowflake key-pair (JWT) authentication.
*	The private key cannot be passed as a password, so it has to travel in the connect string.
*	Anything already named in the -connect attribute wins - a hand written connect string is never overridden.
* @param $params array - parsed connect params (-connect or -dbname, -dbuser, -dbcert, -dbcertpass, -dbauth)
* @return string - the ODBC connect string, or an empty string if there is no DSN to build on
* @exclude  - this function is for internal use and thus excluded from the manual
* @usage $connect_name=snowflakeCertConnectString($params);
*/
function snowflakeCertConnectString($params=array()){
	$connect='';
	if(isset($params['-connect']) && commonStrlen(trim($params['-connect']))){
		$connect=trim($params['-connect']);
	}
	elseif(isset($params['-dbname']) && commonStrlen(trim($params['-dbname']))){
		$connect=trim($params['-dbname']);
	}
	if(!commonStrlen($connect)){return '';}
	$adds=array();
	if(isset($params['-dbuser']) && commonStrlen($params['-dbuser'])){
		$adds['UID']=$params['-dbuser'];
	}
	$adds['AUTHENTICATOR']=isset($params['-dbauth']) && commonStrlen($params['-dbauth']) ? $params['-dbauth'] : 'SNOWFLAKE_JWT';
	if(isset($params['-dbcert']) && commonStrlen($params['-dbcert'])){
		$adds['PRIV_KEY_FILE']=$params['-dbcert'];
	}
	if(isset($params['-dbcertpass']) && commonStrlen($params['-dbcertpass'])){
		$adds['PRIV_KEY_FILE_PWD']=$params['-dbcertpass'];
	}
	return snowflakeConnectStringAdd($connect,$adds);
}
//---------- begin function snowflakeConnectStringAdd ----------
/**
* @describe appends key=value attributes to an ODBC connect string, skipping any key the string already names.
*	A bare DSN name is turned into DSN=name first so the driver manager reads it as a connect string.
* @param $connect string - a DSN name or an ODBC connect string
* @param $adds array - key=>value attributes to append
* @return string - the ODBC connect string, or an empty string if $connect is empty
* @exclude  - this function is for internal use and thus excluded from the manual
* @usage $connect=snowflakeConnectStringAdd('snowflake_prod',array('default_varchar_size'=>16384));
*/
function snowflakeConnectStringAdd($connect,$adds=array()){
	$connect=trim((string)$connect);
	if(!commonStrlen($connect)){return '';}
	//a bare DSN name has to become DSN=name so the driver manager reads it as a connect string
	if(!stringContains($connect,'=')){$connect="DSN={$connect}";}
	$connect=rtrim($connect,'; ');
	foreach($adds as $k=>$v){
		if(preg_match('/(^|;)\s*'.preg_quote($k,'/').'\s*=/i',$connect)){continue;}
		$connect.=";{$k}={$v}";
	}
	return $connect;
}
//---------- begin function snowflakeSessionAttributes ----------
/**
* @describe connect string attributes for the warehouse, role and schema set on the <database> tag (bug #84)
* @param $params array - parsed connect params (-dbwarehouse, -dbrole, -dbschema)
* @return array - only the ones that are set
* @exclude  - this function is for internal use and thus excluded from the manual
* @usage $connect=snowflakeConnectStringAdd($connect,snowflakeSessionAttributes($params));
*/
function snowflakeSessionAttributes($params=array()){
	$adds=array();
	foreach(array('warehouse','role','schema') as $k){
		$v=isset($params["-db{$k}"])?trim((string)$params["-db{$k}"]):'';
		//a semicolon would start another attribute
		if(!commonStrlen($v) || stringContains($v,';')){continue;}
		$adds[$k]=$v;
	}
	return $adds;
}
//---------- begin function snowflakeParseConnectParams ----------
/**
* @describe parses the params array and checks in the CONFIG if missing
* @param $params array 
* @exclude  - this function is for internal use and thus excluded from the manual
* @return $params array
* @usage 
*	loadExtras('snowflake');
*	$params=snowflakeParseConnectParams($params);
*/
function snowflakeParseConnectParams($params=array()){
	global $CONFIG;
	global $DATABASE;
	global $USER;
	if(!is_array($params)){$params=array();}
	if(isset($CONFIG['db']) && isset($DATABASE[$CONFIG['db']])){
		foreach($CONFIG as $k=>$v){
			if(preg_match('/^snowflake/i',$k)){unset($CONFIG[$k]);}
		}
		foreach($DATABASE[$CONFIG['db']] as $k=>$v){
			if(strtolower($k)=='cursor'){
				switch(strtoupper($v)){
					case 'SQL_CUR_USE_ODBC':$params['-cursor']=SQL_CUR_USE_ODBC;break;
					case 'SQL_CUR_USE_IF_NEEDED':$params['-cursor']=SQL_CUR_USE_IF_NEEDED;break;
					case 'SQL_CUR_USE_DRIVER':$params['-cursor']=SQL_CUR_USE_DRIVER;break;
				}
			}
			else{
				$params["-{$k}"]=$v;
			}
			
		}
	}
	//check for user specific
	if(strlen($USER['username'])){
		foreach($params as $k=>$v){
			if(stringEndsWith($k,"_{$USER['username']}")){
				$nk=str_replace("_{$USER['username']}",'',$k);
				unset($params[$k]);
				$params[$nk]=$v;
			}
		}
	}
	if(!isset($params['-dbname'])){
		if(isset($CONFIG['snowflake_connect'])){
			$params['-dbname']=$CONFIG['snowflake_connect'];
			$params['-dbname_source']="CONFIG snowflake_connect";
		}
		elseif(isset($CONFIG['dbname_snowflake'])){
			$params['-dbname']=$CONFIG['dbname_snowflake'];
			$params['-dbname_source']="CONFIG dbname_snowflake";
		}
		elseif(isset($CONFIG['snowflake_dbname'])){
			$params['-dbname']=$CONFIG['snowflake_dbname'];
			$params['-dbname_source']="CONFIG snowflake_dbname";
		}
		else{return 'snowflakeParseConnectParams Error: No dbname set';}
	}
	else{
		$params['-dbname_source']="passed in";
	}
	if(!isset($params['-dbuser'])){
		if(isset($CONFIG['dbuser_snowflake'])){
			$params['-dbuser']=$CONFIG['dbuser_snowflake'];
			$params['-dbuser_source']="CONFIG dbuser_snowflake";
		}
		elseif(isset($CONFIG['snowflake_dbuser'])){
			$params['-dbuser']=$CONFIG['snowflake_dbuser'];
			$params['-dbuser_source']="CONFIG snowflake_dbuser";
		}
		else{return 'snowflakeParseConnectParams Error: No dbuser set';}
	}
	else{
		$params['-dbuser_source']="passed in";
	}
	//dbcert - path to the PKCS#8 private key (rsa_key.p8) used for snowflake key-pair (JWT) auth.
	//	the matching public key must be registered on the snowflake user: ALTER USER x SET RSA_PUBLIC_KEY='...'
	if(!isset($params['-dbcert'])){
		if(isset($CONFIG['dbcert_snowflake'])){
			$params['-dbcert']=$CONFIG['dbcert_snowflake'];
			$params['-dbcert_source']="CONFIG dbcert_snowflake";
		}
		elseif(isset($CONFIG['snowflake_dbcert'])){
			$params['-dbcert']=$CONFIG['snowflake_dbcert'];
			$params['-dbcert_source']="CONFIG snowflake_dbcert";
		}
	}
	else{
		$params['-dbcert_source']="passed in";
	}
	//dbcertpass - passphrase protecting the private key. omit for an unencrypted key
	if(!isset($params['-dbcertpass'])){
		if(isset($CONFIG['dbcertpass_snowflake'])){
			$params['-dbcertpass']=$CONFIG['dbcertpass_snowflake'];
			$params['-dbcertpass_source']="CONFIG dbcertpass_snowflake";
		}
		elseif(isset($CONFIG['snowflake_dbcertpass'])){
			$params['-dbcertpass']=$CONFIG['snowflake_dbcertpass'];
			$params['-dbcertpass_source']="CONFIG snowflake_dbcertpass";
		}
	}
	else{
		$params['-dbcertpass_source']="passed in";
	}
	//dbpass is NOT required when a dbcert is set - key-pair auth replaces the password entirely
	if(!isset($params['-dbpass'])){
		if(isset($CONFIG['dbpass_snowflake'])){
			$params['-dbpass']=$CONFIG['dbpass_snowflake'];
			$params['-dbpass_source']="CONFIG dbpass_snowflake";
		}
		elseif(isset($CONFIG['snowflake_dbpass'])){
			$params['-dbpass']=$CONFIG['snowflake_dbpass'];
			$params['-dbpass_source']="CONFIG snowflake_dbpass";
		}
		elseif(!isset($params['-dbcert'])){return 'snowflakeParseConnectParams Error: No dbpass or dbcert set';}
		else{$params['-dbpass']='';}
	}
	else{
		$params['-dbpass_source']="passed in";
	}
	//warehouse, role and schema for the session
	foreach(array('dbwarehouse','dbrole','dbschema') as $k){
		if(isset($params["-{$k}"])){continue;}
		if(isset($CONFIG["{$k}_snowflake"])){$params["-{$k}"]=$CONFIG["{$k}_snowflake"];}
		elseif(isset($CONFIG["snowflake_{$k}"])){$params["-{$k}"]=$CONFIG["snowflake_{$k}"];}
	}
	//dbauth - authenticator. defaults to SNOWFLAKE_JWT whenever a dbcert is in play
	if(isset($params['-dbcert']) && commonStrlen($params['-dbcert']) && !isset($params['-dbauth'])){
		$params['-dbauth']='SNOWFLAKE_JWT';
		$params['-dbauth_source']="defaulted for dbcert";
	}
	if(isset($CONFIG['snowflake_cursor'])){
		switch(strtoupper($CONFIG['snowflake_cursor'])){
			case 'SQL_CUR_USE_ODBC':$params['-cursor']=SQL_CUR_USE_ODBC;break;
			case 'SQL_CUR_USE_IF_NEEDED':$params['-cursor']=SQL_CUR_USE_IF_NEEDED;break;
			case 'SQL_CUR_USE_DRIVER':$params['-cursor']=SQL_CUR_USE_DRIVER;break;
		}
	}
	//cursor - default to SQL_CUR_USE_DRIVER. SQL_CUR_USE_ODBC loads the unixODBC cursor library, which
	//	segfaults the process at shutdown with the Snowflake driver (php-fpm worker dies -> 503)
	if(!isset($params['-cursor'])){
		$params['-cursor']=SQL_CUR_USE_DRIVER;
		$params['-cursor_source']="default";
	}
	//default_varchar_size - the driver defaults to 128M chars, so every unsized VARCHAR reports a 512 MB
	//	display size and PHP ODBC allocates a fetch buffer that big per column (memory exhausted).
	//	set default_varchar_size="0" on the database tag to leave the driver default alone
	if(!isset($params['-default_varchar_size'])){
		if(isset($CONFIG['snowflake_default_varchar_size'])){
			$params['-default_varchar_size']=$CONFIG['snowflake_default_varchar_size'];
			$params['-default_varchar_size_source']="CONFIG snowflake_default_varchar_size";
		}
		else{
			$params['-default_varchar_size']=16384;
			$params['-default_varchar_size_source']="default";
		}
	}
	return $params;
}
//---------- begin function snowflakeDBConnect ----------
/**
* @describe connects to a snowflake database via odbc and returns the odbc resource
* @param $param array 
*   [-single] - if you pass in -single it will connect using odbc_connect instead of odbc_pconnect and return the connection
* @return $dbh_snowflake resource - returns the snowflake connection resource
* @exclude  - this function is for internal use and thus excluded from the manual
* @usage 
*	loadExtras('snowflake');
*	$dbh_snowflake=snowflakeDBConnect($params);
*/
function snowflakeDBConnect($params=array()){
	global $dbh_snowflake;
	if(!is_array($params) && $params=='single'){$params=array('-single'=>1);}
	$params=snowflakeParseConnectParams($params);
	if(isset($params['-connect'])){
		$connect_name=$params['-connect'];
	}
	elseif(isset($params['-dbname'])){
		$connect_name=$params['-dbname'];
	}
	else{
		debugValue(array("snowflakeDBConnect error: no dbname or connect param",snowflakeMaskConnectParams($params)));
		return null;
	}
	//key-pair (JWT) auth - the private key has to travel in the connect string instead of the password.
	//	PHP wraps the connect string as DSN=<string>;UID=<u>;PWD=<p> when a user AND password are passed in,
	//	which the driver manager then reads as a DSN name, so both must be empty here.
	$dbuser=isset($params['-dbuser']) ? $params['-dbuser'] : '';
	$dbpass=isset($params['-dbpass']) ? $params['-dbpass'] : '';
	if(isset($params['-dbcert']) && commonStrlen($params['-dbcert'])){
		$certerr=snowflakeCertFileCheck($params['-dbcert']);
		if(commonStrlen($certerr)){
			$error=array("snowflakeDBConnect Error",$certerr);
			debugValue($error);
			return json_encode($error);
		}
		$params['-connect']=$connect_name=snowflakeCertConnectString($params);
		$dbuser='';
		$dbpass='';
	}
	//without these a query fails with "No active warehouse" unless the snowflake user or the DSN has a default
	$session=snowflakeSessionAttributes($params);
	if(count($session)){
		$params['-connect']=$connect_name=snowflakeConnectStringAdd($connect_name,$session);
	}
	//cap the size the driver reports for unsized VARCHAR columns (see snowflakeParseConnectParams)
	if(isset($params['-default_varchar_size']) && isNum($params['-default_varchar_size']) && (int)$params['-default_varchar_size'] > 0){
		$params['-connect']=$connect_name=snowflakeConnectStringAdd($connect_name,array('default_varchar_size'=>(int)$params['-default_varchar_size']));
	}
	$cursor=isset($params['-cursor']) ? $params['-cursor'] : SQL_CUR_USE_DRIVER;
	if(isset($params['-single'])){
		$dbh_snowflake_single = odbc_connect($connect_name,$dbuser,$dbpass,$cursor);
		if(!snowflakeIsResourceOrObject($dbh_snowflake_single)){
			$e=odbc_errormsg();
			$error=array("snowflakeDBConnect Error",$e);
	    	debugValue($error);
	    	return json_encode($error);
		}
		return $dbh_snowflake_single;
	}
	
	if(snowflakeIsResourceOrObject($dbh_snowflake)){return $dbh_snowflake;}

	try{
		$dbh_snowflake = @odbc_pconnect($connect_name,$dbuser,$dbpass,$cursor);
		if(!snowflakeIsResourceOrObject($dbh_snowflake)){
			//wait a few seconds and try again
			sleep(5);
			$dbh_snowflake = @odbc_pconnect($connect_name,$dbuser,$dbpass,$cursor);
			if(!snowflakeIsResourceOrObject($dbh_snowflake)){
				$e=odbc_errormsg();
				$error=array("snowflakeDBConnect Error",$e,snowflakeMaskConnectParams($params));
			    debugValue($error);
			    return json_encode($error);
			}
		}
		if(!snowflakeIsResourceOrObject($dbh_snowflake)){
			//wait a few seconds and try a third time
			sleep(5);
			$dbh_snowflake = @odbc_pconnect($connect_name,$dbuser,$dbpass,$cursor);
			if(!snowflakeIsResourceOrObject($dbh_snowflake)){
				$e=odbc_errormsg();
				$error=array("snowflakeDBConnect Error",$e,snowflakeMaskConnectParams($params));
			    debugValue($error);
			    return json_encode($error);
			}
		}
		return $dbh_snowflake;
	}
	catch (Exception $e) {
		$error=array("snowflakeDBConnect Exception",$e);
	    debugValue($error);
	    return json_encode($error);
	}
}
//---------- begin function snowflakeIsDBTable ----------
/**
* @describe returns true if table exists
* @param $tablename string - table name
* @param $schema string - schema name
* @param $params array
* @return boolean returns true if table exists
* @usage 
*	loadExtras('snowflake');
*	if(snowflakeIsDBTable('abc','abcschema')){...}
*/
function snowflakeIsDBTable($table,$params=array()){
	if(!strlen($table)){
		$error=array("snowflakeIsDBTable Error","No table");
	    debugValue($error);
	    return false;
	}
	//split out table and schema
	$parts=preg_split('/\./',$table);
	switch(count($parts)){
		case 1:
			$error=array("snowflakeIsDBTable Error","No schema defined in tablename");
	    	debugValue($error);
	    	return false;
		break;
		case 2:
			$schema=$parts[0];
			$table=$parts[1];
		break;
		default:
			$error=array("snowflakeIsDBTable Error","To many parts");
	    	debugValue($error);
	    	return false;
		break;
	}
	$tables=snowflakeGetDBTables($params);
	foreach($tables as $name){
		if(strtolower($table) == strtolower($name)){return true;}
	}
    return false;
}
//---------- begin function snowflakeClearConnection ----------
/**
* @describe clears the snowflake database connection
* @return boolean returns true if query succeeded
* @usage 
*	loadExtras('snowflake');
*	$ok=snowflakeClearConnection();
*/
function snowflakeClearConnection(){
	global $dbh_snowflake;
	$dbh_snowflake='';
	return true;
}
//---------- begin function snowflakeExecuteSQL ----------
/**
* @describe executes a query and returns without parsing the results
* @param $query string - query to execute
* @param $params array
* @return boolean returns true if query succeeded
* @usage 
*	loadExtras('snowflake');
*	$ok=snowflakeExecuteSQL("truncate table abc");
*/
function snowflakeExecuteSQL($query,$params=array()){
	global $DATABASE;
	$DATABASE['_lastquery']=array(
		'start'=>microtime(true),
		'stop'=>0,
		'time'=>0,
		'error'=>'',
		'query'=>$query,
		'function'=>'snowflakeExecuteSQL'
	);
	global $dbh_snowflake;
	$dbh_snowflake=snowflakeDBConnect($params);
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$dbh_snowflake='';
		usleep(100);
		$dbh_snowflake=snowflakeDBConnect($params);
	}
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$DATABASE['_lastquery']['error']=odbc_errormsg();
		debugValue($DATABASE['_lastquery']);
    	return 0;
	}
	try{
		$result=odbc_exec($dbh_snowflake,$query);
		if(!$result){
			$DATABASE['_lastquery']['error']=odbc_errormsg($dbh_snowflake);
			debugValue($DATABASE['_lastquery']);
	    	return 0;
		}
		odbc_free_result($result);
		$DATABASE['_lastquery']['stop']=microtime(true);
		$DATABASE['_lastquery']['time']=$DATABASE['_lastquery']['stop']-$DATABASE['_lastquery']['start'];
		return 1;
	}
	catch (Exception $e) {
		$DATABASE['_lastquery']['error']=$e->errorInfo;
		debugValue($DATABASE['_lastquery']);
    	return 0;
	}
	return true;
}
//---------- begin function snowflakeAddDBRecord ----------
/**
* @describe adds a records from params passed in.
*  if cdate, and cuser exists as fields then they are populated with the create date and create username
* @param $params array
* 	other field=>value pairs to add to the record
* @return integer returns the autoincriment key
* @usage 
*	loadExtras('snowflake');
*	$id=snowflakeAddDBRecord(array('-table'=>'abc','name'=>'bob','age'=>25));
*/
function snowflakeAddDBRecord($params){
	global $snowflakeAddDBRecordCache;
	global $USER;
	global $dbh_snowflake;
	if(!isset($params['-table'])){return 'snowflakeAddDBRecord error: No table.';}
	$fields=snowflakeGetDBFieldInfo($params['-table'],$params);
	$opts=array();
	if(isset($fields['cdate'])){
		$params['cdate']=strtoupper(date('d-M-Y  H:i:s'));
	}
	elseif(isset($fields['_cdate'])){
		$params['_cdate']=strtoupper(date('d-M-Y  H:i:s'));
	}
	if(isset($fields['cuser'])){
		$params['cuser']=$USER['username'];
	}
	elseif(isset($fields['_cuser'])){
		$params['_cuser']=$USER['username'];
	}
	$valstr='';
	foreach($params as $k=>$v){
		$k=strtolower($k);
		if(!strlen(trim($v))){continue;}
		if(!isset($fields[$k])){continue;}
		//fix array values
		if(is_array($v)){$v=implode(':',$v);}
		switch(strtolower($fields[$k]['type'])){
        	case 'date':
				if($k=='cdate' || $k=='_cdate'){
					$v=date('Y-m-d',strtotime($v));
				}
        	break;
			case 'nvarchar':
			case 'nchar':
				$v=snowflakeConvert2UTF8($v);
        	break;
		}
		//support for nextval
		if(preg_match('/\.nextval$/',$v)){
			$opts['bindings'][]=$v;
        	$opts['fields'][]=trim(strtoupper($k));
		}
		else{
			$opts['values'][]=$v;
			$opts['bindings'][]='?';
        	$opts['fields'][]=trim(strtoupper($k));
		}
	}
	$fieldstr=implode('","',$opts['fields']);
	$bindstr=implode(',',$opts['bindings']);
    $query=<<<ENDOFQUERY
		INSERT INTO {$params['-table']}
			("{$fieldstr}")
		VALUES
			({$bindstr})
ENDOFQUERY;
	global $dbh_snowflake;
	$dbh_snowflake=snowflakeDBConnect($params);
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$dbh_snowflake='';
		usleep(100);
		$dbh_snowflake=snowflakeDBConnect($params);
	}
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
    	$e=odbc_errormsg();
    	debugValue(array("snowflakeAddRecord Connect Error",$e));
    	return json_encode($e);
	}
	try{
		if(!isset($snowflakeAddDBRecordCache[$params['-table']]['stmt'])){
			$snowflakeAddDBRecordCache[$params['-table']]['stmt']    = odbc_prepare($dbh_snowflake, $query);
			if(!snowflakeIsResourceOrObject($snowflakeAddDBRecordCache[$params['-table']]['stmt'])){
				$e=odbc_errormsg();
				$err=array("snowflakeAddDBRecord prepare Error",$e,$query);
				debugValue($err);
				return printValue($err);
			}
		}
		
		$success = odbc_execute($snowflakeAddDBRecordCache[$params['-table']]['stmt'],$opts['values']);
		if(!$success){
			$e=odbc_errormsg();
			debugValue(array("snowflakeAddDBRecord Execute Error",$e,$opts));
    		return "snowflakeAddDBRecord Execute Error".printValue($e);
		}
		if(isset($params['-noidentity'])){return $success;}
		$result2=odbc_exec($dbh_snowflake,"SELECT top 1 ifnull(CURRENT_IDENTITY_VALUE(),0) as cval from {$params['-table']};");
		$row=odbc_fetch_array($result2,0);
		odbc_free_result($result2);
		$row=array_change_key_case($row);
		if(isset($row['cval'])){return $row['cval'];}
		return "snowflakeAddDBRecord Identity Error".printValue($row).printValue($opts);
		//echo "result2:".printValue($row);
	}
	catch (Exception $e) {
		$err=$e->errorInfo;
		$err['query']=$query;
		$recs=array($err);
		debugValue(array("snowflakeAddDBRecord Try Error",$e));
		return "snowflakeAddDBRecord Try Error".printValue($err);
	}
	return 0;
}
//---------- begin function snowflakeEditDBRecord ----------
/**
* @describe edits a record from params passed in based on where.
*  if edate, and euser exists as fields then they are populated with the edit date and edit username
* @param $params array
*   -table - name of the table to add to
*   -where - filter criteria
* 	other field=>value pairs to edit
* @return boolean returns true on success
* @usage 
*	loadExtras('snowflake');
*	$id=snowflakeEditDBRecord(array('-table'=>'abc','-where'=>"id=3",'name'=>'bob','age'=>25));
*/
function snowflakeEditDBRecord($params,$id=0,$opts=array()){
	mb_internal_encoding("UTF-8");
	//check for function overload: editDBRecord(table,id,opts());
	if(!is_array($params) && strlen($params) && isNum($id) && $id > 0 && is_array($opts) && count($opts)){
		$opts['-table']=$params;
		$opts['-where']="_id={$id}";
		$params=$opts;
	}
	if(!isset($params['-table'])){return 'snowflakeEditDBRecord error: No table specified.';}
	if(!isset($params['-where'])){return 'snowflakeEditDBRecord error: No where specified.';}
	global $USER;
	$fields=snowflakeGetDBFieldInfo($params['-table'],$params);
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
	$vals=array();
	$updates=array();
	foreach($params as $k=>$v){
		$k=strtolower($k);
		if(!isset($fields[$k])){continue;}
		//fix array values
		if(is_array($v)){$v=implode(':',$v);}
		switch(strtolower($fields[$k]['type'])){
			case 'nvarchar':
			case 'nchar':
				$v=snowflakeConvert2UTF8($v);
			break;
        	case 'date':
				if($k=='edate' || $k=='_edate'){
					$v=date('Y-m-d',strtotime($v));
				}
        	break;
		}
		$updates[]="{$k}=?";
		$vals[]=$v;
	}
	$updatestr=implode(', ',$updates);
    $query=<<<ENDOFQUERY
		UPDATE {$params['-table']}
		SET {$updatestr}
		WHERE {$params['-where']}
ENDOFQUERY;
	global $dbh_snowflake;
	$dbh_snowflake=snowflakeDBConnect($params);
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$dbh_snowflake='';
		usleep(100);
		$dbh_snowflake=snowflakeDBConnect($params);
	}
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
    	$e=odbc_errormsg();
    	debugValue(array("snowflakeEditRecord Connect Error",$e));
    	return json_encode($e);
	}
	try{
		$snowflake_stmt    = odbc_prepare($dbh_snowflake, $query);
		if(!snowflakeIsResourceOrObject($snowflake_stmt)){
			$e=odbc_errormsg();
			debugValue(array("snowflakeEditDBRecord2 prepare Error",$e));
    		return 0;
		}
		$success = odbc_execute($snowflake_stmt,$vals);
	}
	catch (Exception $e) {
		debugValue(array("snowflakeEditDBRecord2 try Error",$e));
    	return 0;
	}
	return 1;
}
//---------- begin function snowflakeReplaceDBRecord ----------
/**
* @describe updates or adds a record from params passed in.
*  if cdate, and cuser exists as fields then they are populated with the create date and create username
* @param $params array
*   -table - name of the table to add to
* 	other field=>value pairs to add/edit to the record
* @return integer returns the autoincriment key
* @usage 
*	loadExtras('snowflake');
*	$id=snowflakeReplaceDBRecord(array('-table'=>'abc','name'=>'bob','age'=>25));
*/
function snowflakeReplaceDBRecord($params){
	global $USER;
	if(!isset($params['-table'])){
		$error=array("snowflakeReplaceDBRecord Error",'No table');
		debugValue($error);
		return json_encode($error);
	}
	$fields=snowflakeGetDBFieldInfo($params['-table'],$params);
	$opts=array();
	if(isset($fields['cdate'])){
		$opts['fields'][]='CDATE';
		$opts['values'][]=strtoupper(date('d-M-Y  H:i:s'));
	}
	if(isset($fields['cuser'])){
		$opts['fields'][]='CUSER';
		$opts['values'][]=$USER['username'];
	}
	$valstr='';
	foreach($params as $k=>$v){
		$k=strtolower($k);
		if(!strlen(trim($v))){continue;}
		if(!isset($fields[$k])){continue;}
		//skip cuser and cdate - already set
		if($k=='cuser' || $k=='cdate'){continue;}
		//fix array values
		if(is_array($v)){$v=implode(':',$v);}
		//take care of single quotes in value
		$v=str_replace("'","''",$v);
		switch(strtolower($fields[$k]['type'])){
        	case 'integer':
        	case 'number':
        		$opts['values'][]=$v;
        	break;
			case 'nvarchar':
			case 'nchar':
				//add N before the value to handle utf8 inserts
				$opts['values'][]="N'{$v}'";
			break;
        	default:
        		$opts['values'][]="'{$v}'";
        	break;
		}
        $opts['fields'][]=trim(strtoupper($k));
	}
	$fieldstr=implode('","',$opts['fields']);
	$valstr=implode(',',$opts['values']);
    $query=<<<ENDOFQUERY
		REPLACE {$params['-table']}
		("{$fieldstr}")
		values({$valstr})
		WITH PRIMARY KEY
ENDOFQUERY;
	global $dbh_snowflake;
	$dbh_snowflake=snowflakeDBConnect($params);
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$dbh_snowflake='';
		usleep(100);
		$dbh_snowflake=snowflakeDBConnect($params);
	}
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
    	$e=odbc_errormsg();
    	debugValue(array("snowflakeReplaceDBRecord Connect Error",$e));
    	return json_encode($e);
	}
	try{
		$result=odbc_exec($dbh_snowflake,$query);
		if(!$result){
			$error=array("snowflakeReplaceDBRecord Error",odbc_errormsg($dbh_snowflake),$query);
			debugValue($error);
			return json_encode($error);
		}
	}
	catch (Exception $e) {
		if($result){odbc_free_result($result);}
		$error=array("snowflakeReplaceDBRecord Error",$e,$query);
		debugValue($error);
		return json_encode($error);
	}
	odbc_free_result($result);
	return true;
}
//---------- begin function snowflakeGetDBRecords
/**
* @describe returns and array of records
* @param params array - requires either -table or a raw query instead of params
*	[-table] string - table name.  Use this with other field/value params to filter the results
*	[-limit] mixed - query record limit.  Defaults to CONFIG['paging'] if set in config.xml otherwise 25
*	[-offset] mixed - query offset limit
*	[-fields] mixed - fields to return
*	[-where] string - string to add to where clause
*	[-filter] string - string to add to where clause
* @return array - set of records
* @usage
*	loadExtras('snowflake');
*	$recs=snowflakeGetDBRecords(array('-table'=>'notes','name'=>'bob'));
*	$recs=snowflakeGetDBRecords("select * from notes where name='bob'");
*/
function snowflakeGetDBRecords($params){
	global $USER;
	global $CONFIG;
	if(empty($params['-table']) && !is_array($params)){
		$params=trim($params);
		if(preg_match('/^(select|exec|with|explain|returning|show|call)[\t\s\ \r\n]/i',$params)){
			//they just entered a query
			$query=$params;
			$params=array();
		}
		else{
			$ok=snowflakeExecuteSQL($params);
			return $ok;
		}
	}
	elseif(isset($params['-query'])){
		$query=$params['-query'];
		unset($params['-query']);
	}
	else{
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
		$fields=snowflakeGetDBFieldInfo($params['-table'],$params);
		$ands=array();
		foreach($params as $k=>$v){
			$k=strtolower($k);
			if(!strlen(trim($v))){continue;}
			if(!isset($fields[$k])){continue;}
			if(is_array($params[$k])){
	            $params[$k]=implode(':',$params[$k]);
			}
	        $params[$k]=str_replace("'","''",$params[$k]);
	        $v=strtoupper($params[$k]);
	        $ands[]="upper({$k})='{$v}'";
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
	    $query="SELECT {$params['-fields']} FROM {$params['-table']} {$wherestr}";
	    if(isset($params['-order'])){
    		$query .= " ORDER BY {$params['-order']}";
    	}
    	//offset and limit
    	if(!isset($params['-nolimit'])){
	    	$offset=isset($params['-offset'])?$params['-offset']:0;
	    	$limit=25;
	    	if(!empty($params['-limit'])){$limit=$params['-limit'];}
	    	elseif(!empty($CONFIG['paging'])){$limit=$CONFIG['paging'];}
	    	$query .= " LIMIT {$limit} OFFSET {$offset}";
	    }
	}
	if(isset($params['-debug'])){return $query;}
	if(isset($params['-queryonly'])){return $query;}
	$recs=snowflakeQueryResults($query,$params);
	//echo "HERE".printValue($recs);exit;
	return $recs;
}
//---------- begin function snowflakeGetDBSchemas ----------
/**
* @describe returns an array of system tables
* @param $params array
* @return boolean returns true on success
* @usage
*	$schemas=snowflakeGetDBSchemas();
*/
function snowflakeGetDBSchemas($params=array()){
	global $dbh_snowflake;
	$dbh_snowflake=snowflakeDBConnect($params);
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$dbh_snowflake='';
		usleep(100);
		$dbh_snowflake=snowflakeDBConnect($params);
	}
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
    	$e=odbc_errormsg();
    	debugValue(array("snowflakeGetDBSchemas Connect Error",$e));
    	return json_encode($e);
	}
	try{
		$result=odbc_tables($dbh_snowflake);
		if(!$result){
			$e=odbc_errormsg($dbh_snowflake);
			$error=array("snowflakeGetDBSchemas Error",$e);
			debugValue($error);
			return json_encode($error);
		}
	}
	catch (Exception $e) {
		$error=array("snowflakeGetDBSchemas Error",$e);
		debugValue($error);
		return json_encode($error);
	}
	$recs=array();
	while(odbc_fetch_row($result)){
		if(odbc_result($result,"TABLE_TYPE")!="TABLE"){continue;}
		$schem=odbc_result($result,"TABLE_SCHEM");
		if(in_array($schem,$recs)){continue;}
		$recs[]=$schem;
	}
	odbc_free_result($result);
    return $recs;
}
//---------- begin function snowflakeGetDBTables ----------
/**
* @describe returns an array of tables
* @param $params array
* @return boolean returns true on success
* @usage 
*	loadExtras('snowflake');
*	$tables=snowflakeGetDBTables();
*/
function snowflakeGetDBTables($params=array()){
	global $CONFIG;
	global $DATABASE;
	//best way is to use information_schema.tables
	if(isset($CONFIG['db']) && isset($DATABASE[$CONFIG['db']]['dbschema']) && isset($DATABASE[$CONFIG['db']]['dbname'])){
		$table_schema=strtoupper($DATABASE[$CONFIG['db']]['dbschema']);
		$table_catalog=strtoupper($DATABASE[$CONFIG['db']]['dbname']);
		$query="select table_name from information_schema.tables where table_catalog='{$table_catalog}' and table_schema='{$table_schema}'";
		$recs=snowflakeQueryResults($query,$params);
		$tables=array();
		foreach($recs as $rec){
			$tables[]=strtolower("{$table_schema}.{$rec['table_name']}");
		}
		return $tables;
	}



	global $dbh_snowflake;
	$dbh_snowflake=snowflakeDBConnect($params);
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$dbh_snowflake='';
		usleep(100);
		$dbh_snowflake=snowflakeDBConnect($params);
	}
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
    	$e=odbc_errormsg();
    	debugValue(array("snowflakeGetDBTables Connect Error",$e));
    	return json_encode($e);
	}
	try{
		$result=odbc_tables($dbh_snowflake);
		if(!snowflakeIsResourceOrObject($result)){
			$e=odbc_errormsg($dbh_snowflake);
			$error=array("snowflakeGetDBTables Error",$e);
			debugValue($error);
			return json_encode($error);
		}
	}
	catch (Exception $e) {
		$error=array("snowflakeGetDBTables Error",$e);
		debugValue($error);
		return json_encode($error);
	}
	$tables=array();
	while($row=odbc_fetch_array($result)){
		if(!isset($row['TABLE_TYPE']) || $row['TABLE_TYPE'] != 'TABLE'){continue;}
		if(isset($row['TABLE_OWNER'])){
			$schema=$row['TABLE_OWNER'];
		}
		elseif(isset($row['TABLE_SCHEM'])){
			$schema=$row['TABLE_SCHEM'];
		}
		elseif(isset($row['TABLE_SCHEMA'])){
			$schema=$row['TABLE_SCHEMA'];
		}
		$name=$row['TABLE_NAME'];
		$tables[]="{$schema}.{$name}";
	}
	odbc_free_result($result);
    return $tables;
}
//---------- begin function snowflakeGetDBFieldInfo ----------
/**
* @describe returns an array of field info. fieldname is the key, Each field returns name,type,scale, precision, length, num are
* @param $params array
* @return boolean returns true on success
* @usage
*	loadExtras('snowflake'); 
*	$fieldinfo=snowflakeGetDBFieldInfo('abcschema.abc');
*/
function snowflakeGetDBFieldInfo($table,$params=array()){
	global $CONFIG;
	global $DATABASE;
	$parts=preg_split('/\./',$table);
	$dbname='';
	$schema='';
	switch(count($parts)){
		case 3:
			$dbname=strtoupper($parts[0]);
			$schema=strtoupper($parts[1]);
			$table=strtoupper($parts[2]);
		break;
		case 2:
			$schema=strtoupper($parts[0]);
			$table=strtoupper($parts[1]);
		break;
		default:
			$table=strtoupper($parts[0]);
		break;
	}
	if(empty($schema)){
		$db_key=isset($CONFIG['db']) ? $CONFIG['db'] : '';
		if($db_key && isset($DATABASE[$db_key]['dbschema'])){
			$schema=strtoupper($DATABASE[$db_key]['dbschema']);
		}
		elseif(isset($CONFIG['snowflake_schema'])){
			$schema=strtoupper($CONFIG['snowflake_schema']);
		}
	}
	$catalog = $dbname ? "{$dbname}.information_schema" : "information_schema";
	// CAST character columns to bounded sizes — the Snowflake ODBC driver pre-allocates
	// per-row buffers based on reported max column size. Without CAST, DATA_TYPE is
	// VARCHAR(65535) which causes multi-hundred-MB allocations for any non-trivial table.
	$query=<<<ENDOFQUERY
		SELECT
			CAST(lower(table_name) AS VARCHAR(256)) AS "table",
			CAST(lower(table_name) AS VARCHAR(256)) AS "_dbtable",
			CAST(lower(column_name) AS VARCHAR(256)) AS "name",
			CAST(lower(column_name) AS VARCHAR(256)) AS "_dbfield",
			CAST(lower(data_type) AS VARCHAR(256)) AS "type",
			CAST(lower(data_type) AS VARCHAR(256)) AS "_dbtype",
			numeric_scale AS "scale",
			numeric_precision AS "precision",
			character_maximum_length AS "length"
		FROM {$catalog}.columns
		WHERE
			table_schema='{$schema}'
			AND table_name='{$table}'
		ORDER BY ordinal_position
ENDOFQUERY;
	$params['-index']='_dbfield';
	$recs=snowflakeQueryResults($query,$params);
	foreach($recs as $field=>$rec){
		switch(strtolower($recs[$field]['_dbtype'])){
			case 'bigint':
			case 'integer':
			case 'timestamp':
			case 'date':
			case 'datetime':
			case 'time':
			case 'timestampntz':
				$recs[$field]['_dbtype_ex']=$recs[$field]['_dbtype'];
			break;
			case 'decimal':
			case 'number':
				$recs[$field]['_dbtype_ex']="{$recs[$field]['_dbtype']}({$recs[$field]['precision']},{$recs[$field]['scale']})";
			break;
			default:
				$recs[$field]['_dbtype_ex']="{$recs[$field]['_dbtype']}({$recs[$field]['precision']})";
			break;
		}
	}
	return $recs;
}
//---------- begin function snowflakeGetDBCount--------------------
/**
* @describe returns a record count based on params
* @param params array - requires either -list or -table or a raw query instead of params
*	-table string - table name.  Use this with other field/value params to filter the results
* @return array
* @usage
*	loadExtras('snowflake'); 
*	$cnt=snowflakeGetDBCount(array('-table'=>'states','-where'=>"code like 'M%'"));
*/
function snowflakeGetDBCount($params=array()){
	$params['-fields']="count(*) as cnt";
	unset($params['-order']);
	unset($params['-limit']);
	unset($params['-offset']);
	$recs=snowflakeGetDBRecords($params);
	//if($params['-table']=='states'){echo $query.printValue($recs);exit;}
	if(!isset($recs[0]['cnt'])){
		debugValue(array("snowflakeGetDBCount Error",$recs));
		return 0;
	}
	return $recs[0]['cnt'];
}
//---------- begin function snowflakeQueryHeader ----------
/**
* @describe returns a single row array with the column names
* @param $params array
* @return array a single row array with the column names
* @usage
*	loadExtras('snowflake'); 
*	$recs=snowflakeQueryHeader($query);
*/
function snowflakeQueryHeader($query,$params=array()){
	global $dbh_snowflake;
	$dbh_snowflake=snowflakeDBConnect($params);
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$dbh_snowflake='';
		usleep(100);
		$dbh_snowflake=snowflakeDBConnect($params);
	}
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
    	$e=odbc_errormsg();
    	debugValue(array("snowflakeQueryHeader Connect Error",$e));
    	return json_encode($e);
	}
	if(!preg_match('/limit\ /is',$query)){
		$query .= " limit 0";
	}
	try{
		$result=odbc_exec($dbh_snowflake,$query);
		if(!$result){
			$e=odbc_errormsg($dbh_snowflake);
			$error=array("snowflakeQueryHeader Error",$e,$query);
			debugValue($error);
			return json_encode($error);
		}
	}
	catch (Exception $e) {
		$error=array("snowflakeGetDBSchemas Error",$e,$query);
		debugValue($error);
		return json_encode($error);
	}
	$fields=array();
	for($i=1;$i<=odbc_num_fields($result);$i++){
		$field=strtolower(odbc_field_name($result,$i));
        $fields[]=$field;
    }
    odbc_free_result($result);
    $rec=array();
    foreach($fields as $field){
		$rec[$field]='';
	}
    $recs=array($rec);
	return $recs;
}
//---------- begin function snowflakeQueryResults ----------
/**
* @describe returns the records of a query
* @param $params array
* 	[-filename] - if you pass in a filename then it will write the results to the csv filename you passed in
* @return $recs array
* @usage
*	loadExtras('snowflake'); 
*	$recs=snowflakeQueryResults('select top 50 * from abcschema.abc');
*/
function snowflakeQueryResults($query,$params=array()){
	global $DATABASE;
	//the failure paths of snowflakeQueryResultsRun write $DATABASE['_lastquery']['error'] (or return an error string),
	//but dbLastError() reads the dbSetLast() record - copy the failure there so it can tell "query failed" from "zero rows"
	if(function_exists('dbSetLast')){dbSetLast(array('error'=>'','function'=>'snowflakeQueryResults'));}
	$res=snowflakeQueryResultsRun($query,$params);
	if(function_exists('dbSetLast')){
		$err='';
		if(isset($DATABASE['_lastquery']['error'])){
			$err=$DATABASE['_lastquery']['error'];
			if(is_array($err)){$err=json_encode($err);}
		}
		if(!strlen((string)$err) && is_string($res) && !(isset($params['-filename']) && is_file($res))){$err=$res;}
		if(strlen((string)$err)){dbSetLast(array('error'=>(string)$err));}
	}
	return $res;
}
//---------- begin function snowflakeQueryResultsRun ----------
/**
* @describe does the work for snowflakeQueryResults(); kept separate so the wrapper can record failures in dbLastError()
* @exclude - internal helper for snowflakeQueryResults
* @usage $res=snowflakeQueryResultsRun($query,$params);
*/
function snowflakeQueryResultsRun($query,$params=array()){
	global $DATABASE;
	global $CONFIG;
	$DATABASE['_lastquery']=array(
		'start'=>microtime(true),
		'stop'=>0,
		'time'=>0,
		'error'=>'',
		'query'=>$query,
		'function'=>'snowflakeQueryResults'
	);
	$snowsql=0;
	$db=$CONFIG['db'];
	//echo printValue($DATABASE[$db]);exit;
	if(isset($params['-snowsql']) && $params['-snowsql']==1){$snowsql=1;}
	if(isset($DATABASE[$db]['snowsql']) && $DATABASE[$db]['snowsql']==1){$snowsql=1;}
	//echo $snowsql.printValue($params);exit;
	if ($snowsql==1) {
	    // use snowsql instead of the ODBC driver
	    $wpath = str_replace('\\', '/', getWasqlTempPath());

	    // Derive a lock key:
	    // - If this is a PUT, lock by the target json.gz (prevents dup uploads of the same file)
	    // - Else, lock by sha1($query)
	    $match = [];
	    $putFileBase = '';
	    if (preg_match('/\bPUT\s+file:\/\/(\S+?\.json\.gz)\b/i', $query, $match)) {
	        $putPath = $match[1];
	        $putFileBase = basename($putPath);
	    }
	    $hash = $putFileBase ? sha1("PUT:".$putFileBase) : sha1($query);

	    $sqlfile = "{$wpath}/snowsql_{$hash}.sql";
	    $confile = "{$wpath}/snowsql_{$hash}.conf";
	    $outfile = "{$wpath}/snowsql_{$hash}.csv";          // final, stable target
	    $tmpfile = "{$outfile}.tmp";                         // write-then-rename target
	    $logfile = "{$wpath}/snowsql_{$hash}.log";           // per-hash log (avoid global contention)

	    if (isset($params['-filename'])) {
	        // If caller wants a specific output, we still stage to $tmpfile then copy
	        $outfile = $params['-filename'];
	        $tmpfile = "{$outfile}.tmp";
	    }

	    // ---- LOCK (exclusive) ----
	    $lockfile = "{$wpath}/snowsql_{$hash}.lock";
	    $lockfh = @fopen($lockfile, 'c');
	    if (!$lockfh) {
	        // If we can’t lock, fall back to ODBC path or fail gracefully
	        $DATABASE['_lastquery']['error'] = "Cannot open lock file: {$lockfile}";
	        debugValue($DATABASE['_lastquery']);
	        return 0;
	    }

	    // Optional: wait up to N seconds; change to LOCK_EX|LOCK_NB to fail fast
	    $lockWaitSeconds = isset($params['-lockwait']) ? (int)$params['-lockwait'] : 120;
	    $gotLock = false;
	    $t0 = microtime(true);
	    do {
	        $gotLock = flock($lockfh, LOCK_EX | LOCK_NB);
	        if (!$gotLock) usleep(200000); // 200ms
	    } while (!$gotLock && (microtime(true) - $t0) < $lockWaitSeconds);

	    if (!$gotLock) {
	        // Someone else is running this exact work unit
	        // You can either return 0, or block indefinitely with plain LOCK_EX
	        $DATABASE['_lastquery']['error'] = "Another snowsql run is in progress for key {$hash}";
	        debugValue($DATABASE['_lastquery']);
	        fclose($lockfh);
	        return 0;
	    }

	    // ---- we own the lock now ----

	    // Write SQL + config
	    // (Use the same values you already set from $DATABASE[$db])
	    $ok = setFileContents($sqlfile, $query);

		$accountname='';
	if(isset($DATABASE[$db]['dbaccount'])){
		$accountname=$DATABASE[$db]['dbaccount'];
	}
	elseif(isset($DATABASE[$db]['dbhost'])){
		$accountname=preg_replace('/\.snowflakecomputing\.com.*/i','',$DATABASE[$db]['dbhost']);
	}
		$snowuser=isset($DATABASE[$db]['dbuser']) ? $DATABASE[$db]['dbuser'] : '';
		$snowdbname=isset($DATABASE[$db]['dbname']) ? $DATABASE[$db]['dbname'] : '';
		$snowschema=isset($DATABASE[$db]['dbschema']) ? $DATABASE[$db]['dbschema'] : '';
		$snowwarehouse=isset($DATABASE[$db]['dbwarehouse']) ? $DATABASE[$db]['dbwarehouse'] : '';
		$snowrole=isset($DATABASE[$db]['dbrole']) ? $DATABASE[$db]['dbrole'] : '';
		$snowcert=isset($DATABASE[$db]['dbcert']) ? $DATABASE[$db]['dbcert'] : '';
		$snowcertpass=isset($DATABASE[$db]['dbcertpass']) ? $DATABASE[$db]['dbcertpass'] : '';
		//key-pair (JWT) auth uses private_key_path instead of a password
		if(commonStrlen($snowcert)){
			$certerr=snowflakeCertFileCheck($snowcert);
			if(commonStrlen($certerr)){
				$DATABASE['_lastquery']['error']=$certerr;
				debugValue($DATABASE['_lastquery']);
				flock($lockfh, LOCK_UN);
				fclose($lockfh);
				@unlink($lockfile);
				@unlink($sqlfile);
				return 0;
			}
			$authlines="private_key_path={$snowcert}\nauthenticator=SNOWFLAKE_JWT";
		}
		else{
			$snowpass=isset($DATABASE[$db]['dbpass']) ? $DATABASE[$db]['dbpass'] : '';
			$authlines="password={$snowpass}\nauthenticator=snowflake";
		}
    $constr = <<<ENDOFCON
[connections]
accountname={$accountname}
username={$snowuser}
dbname={$snowdbname}
schemaname={$snowschema}
warehouse={$snowwarehouse}
rolename={$snowrole}
{$authlines}
ENDOFCON;
	    setFileContents($confile, $constr);
	    //the config file holds credentials - keep it to the web server user
	    @chmod($confile, 0600);

	    // Ensure a clean temp target. We DO NOT delete the final file here (other readers might rely on it).
	    if (is_file($tmpfile)) { @unlink($tmpfile); }

	    // Build command with safe quoting
	    $cmd = sprintf(
	        'snowsql --config %s -f %s -o friendly=False -o quiet=true -o echo=false -o output_format=csv -o output_file=%s -o log_file=%s -o log_level=ERROR 2>&1',
	        escapeshellarg($confile),
	        escapeshellarg($sqlfile),
	        escapeshellarg($tmpfile),
	        escapeshellarg($logfile)
	    );

	    $starttime = microtime(true);
	    //snowsql will only take the private key passphrase from the environment, never from the config file
	    $setcertpass=commonStrlen($snowcert) && commonStrlen($snowcertpass) && function_exists('putenv') ? 1 : 0;
	    if($setcertpass==1){putenv("SNOWSQL_PRIVATE_KEY_PASSPHRASE={$snowcertpass}");}
	    $out = cmdResults($cmd);
	    if($setcertpass==1){putenv("SNOWSQL_PRIVATE_KEY_PASSPHRASE");}
	    $DATABASE['_lastquery']['stop'] = microtime(true);
	    $DATABASE['_lastquery']['time'] = $DATABASE['_lastquery']['stop'] - $DATABASE['_lastquery']['start'];

	    // If snowsql succeeded, atomically publish tmp -> final
	    if (is_file($tmpfile)) {
	        // Atomic replace to avoid readers seeing partial files
	        // If caller specified -filename, this writes directly there
	        @rename($tmpfile, $outfile);
	    }

	    // Release the lock ASAP so waiters can proceed (either to read $outfile or to re-run later)
	    flock($lockfh, LOCK_UN);
	    fclose($lockfh);
	    // Optional: clean stale lockfile
	    @unlink($lockfile);

	    if (is_file($outfile)) {
	        if (isset($params['-filename'])) {
	            // Caller just wanted row count; keep their file and don’t delete it here
	            $cnt = getFileLineCount($outfile) - 2;
	            // Cleanup our per-run files
	            @unlink($sqlfile);
	            @unlink($confile);
	            return $cnt;
	        }
	        // Parse CSV into records, then clean up our internal files (keep log for debugging if you want)
	        $recs = getCSVRecords($outfile, $params);
	        @unlink($outfile);   // delete if you don’t want caching; or keep & add a TTL cache if desired
	        @unlink($sqlfile);
	        @unlink($confile);
	        return $recs;
	    }

	    // Failed path
	    debugValue($out);
	    @unlink($tmpfile);
	    @unlink($sqlfile);
	    @unlink($confile);
	    return array();
	}

	global $snowflakeStopProcess;
	$starttime=microtime(true);
	global $dbh_snowflake;
	$dbh_snowflake=snowflakeDBConnect($params);
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$dbh_snowflake='';
		usleep(100);
		$dbh_snowflake=snowflakeDBConnect($params);
	}
	if(!snowflakeIsResourceOrObject($dbh_snowflake)){
		$DATABASE['_lastquery']['error']='connect failed: '.odbc_errormsg();
		debugValue($DATABASE['_lastquery']);
    	return 0;
	}
	try{
		$result=odbc_exec($dbh_snowflake,$query);
		if(!$result){
			$e=odbc_errormsg($dbh_snowflake);
			$error=array("snowflakeQueryResults Error",$e,$query);
			if(!strlen($e)){return json_encode($error);}
			if(stringContains($e,'session not connected') || stringContains($e,'Receive Error')){
				$dbh_snowflake='';
				usleep(200);
				odbc_close_all();
				$dbh_snowflake=snowflakeDBConnect($params);
				$result=odbc_exec($dbh_snowflake,$query);
				if(!$result){
					$DATABASE['_lastquery']['error']='connect failed: '.odbc_errormsg($dbh_snowflake);
					debugValue($DATABASE['_lastquery']);
			    	return 0;
				}
			}
			else{
				$DATABASE['_lastquery']['error']='exec failed: '.$e;
				debugValue($DATABASE['_lastquery']);
		    	return 0;
			}
		}
	}
	catch (Exception $e) {
		$DATABASE['_lastquery']['error']='exec failed: '.$e->getMessage();
		debugValue($DATABASE['_lastquery']);
    	return 0;
	}
	$rowcount=odbc_num_rows($result);
	if($rowcount==0 && isset($params['-forceheader'])){
		$fields=array();
		for($i=1;$i<=odbc_num_fields($result);$i++){
			$field=strtolower(odbc_field_name($result,$i));
			$fields[]=$field;
		}
		odbc_free_result($result);
		$rec=array();
		foreach($fields as $field){
			$rec[$field]='';
		}
		$recs=array($rec);
		$DATABASE['_lastquery']['stop']=microtime(true);
		$DATABASE['_lastquery']['time']=$DATABASE['_lastquery']['stop']-$DATABASE['_lastquery']['start'];
		return $recs;
	}
	if(isset($params['-count'])){
		odbc_free_result($result);
		$DATABASE['_lastquery']['stop']=microtime(true);
		$DATABASE['_lastquery']['time']=$DATABASE['_lastquery']['stop']-$DATABASE['_lastquery']['start'];
    	return $rowcount;
	}
	$header=0;
	unset($fh);
	//write to file or return a recordset?
	if(isset($params['-filename'])){
		if(isset($params['-append'])){
			//append
    		$fh = fopen($params['-filename'],"ab");
		}
		else{
			if(file_exists($params['-filename'])){unlink($params['-filename']);}
    		$fh = fopen($params['-filename'],"wb");
		}
		
    	if(!isset($fh) || !snowflakeIsResourceOrObject($fh)){
			odbc_free_result($result);
			$DATABASE['_lastquery']['error']='failed to open file';
			debugValue($DATABASE['_lastquery']);
	    	return 0;
		}
		if(isset($params['-logfile'])){
			setFileContents($params['-logfile'],"Rowcount:".$rowcount.PHP_EOL.$query.PHP_EOL.PHP_EOL);
		}
		
	}
	else{$recs=array();}
	if(isset($params['-binmode'])){
		odbc_binmode($result, $params['-binmode']);
	}
	if(isset($params['-longreadlen'])){
		odbc_longreadlen($result,$params['-longreadlen']);
	}
	$writefile=0;
	if(isset($fh) && snowflakeIsResourceOrObject($fh)){
		$writefile=1;
	}
	$i=0;
	$x=0;
	while($rec=odbc_fetch_array($result)){
		//lowercase the field names
		$rec=array_change_key_case($rec);
	    if(isset($fh) && snowflakeIsResourceOrObject($fh)){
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
			$x++;
			continue;
		}
		elseif(isset($params['-index']) && isset($rec[$params['-index']])){
			$recs[$rec[$params['-index']]]=$rec;
		}
		else{
			$recs[]=$rec;
		}
	}
	odbc_free_result($result);
	if(isset($fh) && snowflakeIsResourceOrObject($fh)){
		@fclose($fh);
		if(isset($params['-logfile']) && file_exists($params['-logfile'])){
			$elapsed=microtime(true)-$starttime;
			appendFileContents($params['-logfile'],"Line count:{$i}, Execute Time: ".verboseTime($elapsed).PHP_EOL);
		}
		$DATABASE['_lastquery']['stop']=microtime(true);
		$DATABASE['_lastquery']['time']=$DATABASE['_lastquery']['stop']-$DATABASE['_lastquery']['start'];
		return $i;
	}
	$DATABASE['_lastquery']['stop']=microtime(true);
	$DATABASE['_lastquery']['time']=$DATABASE['_lastquery']['stop']-$DATABASE['_lastquery']['start'];
	return $recs;
}
function snowflakeConvert2UTF8($content) { 
    if(!mb_check_encoding($content, 'UTF-8') 
        OR !($content === mb_convert_encoding(mb_convert_encoding($content, 'UTF-32', 'UTF-8' ), 'UTF-8', 'UTF-32'))) {

        $content = mb_convert_encoding($content, 'UTF-8'); 

        if (mb_check_encoding($content, 'UTF-8')) { 
            // log('Converted to UTF-8'); 
        } else { 
            // log('Could not converted to UTF-8'); 
        } 
    } 
    return $content; 
}
function snowflakeNamedQueryList(){
	return array(
		array(
			'code'=>'running_queries',
			'icon'=>'icon-spin4',
			'name'=>'Running Queries'
		),
		array(
			'code'=>'sessions',
			'icon'=>'icon-spin8',
			'name'=>'Sessions'
		),
		array(
			'code'=>'table_locks',
			'icon'=>'icon-lock',
			'name'=>'Table Locks'
		),
		array(
			'code'=>'tables',
			'icon'=>'icon-table',
			'name'=>'Tables'
		),
		array(
			'code'=>'functions',
			'icon'=>'icon-th-thumb',
			'name'=>'Functions'
		),
		array(
			'code'=>'procedures',
			'icon'=>'icon-th-thumb-empty',
			'name'=>'Procedures'
		)
	);
}
//---------- begin function snowflakeNamedQuery ----------
/**
* @describe returns pre-build queries based on name
* @param name string
*	[running_queries]
*	[table_locks]
* @return query string
*/
function snowflakeNamedQuery($name,$str=''){
	switch(strtolower($name)){
		case 'kill':
			return "SELECT SYSTEM\$CANCEL_QUERY({$str})";
		break;
		case 'running':
		case 'queries':
		case 'running_queries':
			return <<<ENDOFQUERY
SELECT 
	query_id
	,database_name
	,schema_name
	,query_type
	,user_name
	,role_name
	,warehouse_name
	,start_time
	,query_text
FROM table(information_schema.query_history())
WHERE execution_status='RUNNING'
ORDER BY start_time desc
ENDOFQUERY;
		break;
		case 'sessions':
			//https://docs.snowflake.com/en/sql-reference/functions/query_history.html
			return <<<ENDOFQUERY
SELECT 
	database_name
	,schema_name
	,query_type
	,session_id
	,user_name
	,role_name
	,warehouse_name
	,start_time
	,query_text
FROM table(information_schema.query_history_by_session())
ORDER BY start_time 
ENDOFQUERY;
		break;
		case 'table_locks':
			return <<<ENDOFQUERY
SHOW locks 
ENDOFQUERY;
		break;
		case 'tables':
			return <<<ENDOFQUERY
--SHOW tables
SHOW terse tables
ENDOFQUERY;
		break;
		case 'functions':
			//https://docs.snowflake.com/en/sql-reference/sql/show-user-functions.html
			return <<<ENDOFQUERY
--SHOW external functions
SHOW user functions
ENDOFQUERY;
		break;
		case 'procedures':
			//https://docs.snowflake.com/en/sql-reference/sql/show-procedures.html
			return <<<ENDOFQUERY
SHOW procedures
ENDOFQUERY;
		break;
	}
}