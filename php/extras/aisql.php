<?php
/*
	aisql - read-only SQL for AI tools. Used by php/aisql.php (other WaSQL servers call it) and by wamcp.
	Every query passes aisqlLint() and, on MySQL/MariaDB and Postgres, runs in a read-only transaction, so the
	database itself refuses a write the check missed. Other engines have the check only: give those connections a
	database login that cannot write.
	The key is a "readsql" token (php/usertoken.php). Nothing else accepts it, so it cannot sign in.
	Load with loadExtras('aisql').
*/
//---------- begin function aisqlNormType ----------
/**
* @describe maps a config.xml dbtype to the dialect name the SQL check understands
* @param dbtype string
* @return string - mysql, postgres, mssql, ctree, hana, snowflake, sqlite, oracle or the lowercased input
* @usage $type=aisqlNormType($db['dbtype']);
*/
function aisqlNormType($dbtype){
	$dbtype=strtolower(trim((string)$dbtype));
	$map=array(
		''=>'mysql','mysqli'=>'mysql','mariadb'=>'mysql',
		'postgresql'=>'postgres','pgsql'=>'postgres',
		'sqlsrv'=>'mssql',
		'ctreeace'=>'ctree'
	);
	return isset($map[$dbtype])?$map[$dbtype]:$dbtype;
}
//---------- begin function aisqlScan ----------
/**
* @describe walks a SQL string once, separating code from strings, quoted identifiers and comments
* @param sql string
* @param type string - dialect from aisqlNormType
* @return array - code: strings, comments and quoted identifiers blanked. names: same but quoted identifiers
*	kept with the quotes removed (so "pg_read_file"(..) is still seen). problems: list of messages.
*	Both strings keep the length and newlines of $sql.
* @usage $scan=aisqlScan($sql,'postgres');
*/
function aisqlScan($sql,$type){
	$code=$sql;
	$names=$sql;
	$problems=array();
	$len=strlen($sql);
	$blank=function(&$str,$from,$to){
		for($x=$from;$x<$to;$x++){
			if($str[$x]!=="\n" && $str[$x]!=="\r"){$str[$x]=' ';}
		}
	};
	$line=function($pos) use ($sql){return substr_count(substr($sql,0,$pos),"\n")+1;};
	$i=0;
	while($i<$len){
		$c=$sql[$i];
		$n=($i+1<$len)?$sql[$i+1]:'';
		//line comments. mysql only treats -- as a comment when whitespace (or nothing) follows it
		$isline=false;
		if($c==='-' && $n==='-'){
			$after=($i+2<$len)?$sql[$i+2]:' ';
			$isline=($type!='mysql' || ctype_space($after) || ctype_cntrl($after));
		}
		elseif($c==='#' && $type=='mysql'){$isline=true;}
		if($isline){
			$end=$i+strcspn($sql,"\r\n",$i);
			$blank($code,$i,$end);
			$blank($names,$i,$end);
			$i=$end;
			continue;
		}
		//block comments (postgres and mssql allow them to nest)
		if($c==='/' && $n==='*'){
			$third=substr($sql,$i+2,2);
			if($type=='mysql' && (substr($third,0,1)==='!' || $third==='M!')){
				$problems[]="Line {$line($i)}: executable comments (/*! ... */) are not allowed";
			}
			$depth=1;
			$j=$i+2;
			while($j<$len && $depth>0){
				if($sql[$j]==='*' && $j+1<$len && $sql[$j+1]==='/'){$depth--;$j+=2;continue;}
				if(($type=='postgres' || $type=='mssql') && $sql[$j]==='/' && $j+1<$len && $sql[$j+1]==='*'){$depth++;$j+=2;continue;}
				$j++;
			}
			if($depth>0){$problems[]="Line {$line($i)}: unterminated comment";}
			$blank($code,$i,$j);
			$blank($names,$i,$j);
			$i=$j;
			continue;
		}
		//dollar quoted strings
		if($c==='$' && ($type=='postgres' || $type=='snowflake') && preg_match('/\G\$([A-Za-z_]\w*)?\$/',$sql,$m,0,$i)
			&& ($i==0 || !preg_match('/[\w\$]/',$sql[$i-1]))){
			$tag=$m[0];
			$end=strpos($sql,$tag,$i+strlen($tag));
			if($end===false){$problems[]="Line {$line($i)}: unterminated {$tag} string";$end=$len;}
			else{$end+=strlen($tag);}
			$blank($code,$i,$end);
			$blank($names,$i,$end);
			$i=$end;
			continue;
		}
		//quotes
		$close='';
		$isname=false;
		if($c==="'"){$close="'";}
		elseif($c==='"'){$close='"';$isname=($type!='mysql');}
		elseif($c==='`'){$close='`';$isname=true;}
		elseif($c==='[' && ($type=='mssql' || $type=='sqlite')){$close=']';$isname=true;}
		if($close!==''){
			$escapes=false;
			if($c==="'" || $c==='"'){
				if($type=='mysql' || $type=='snowflake'){$escapes=true;}
				elseif($type=='postgres' && $c==="'" && $i>0 && ($sql[$i-1]==='e' || $sql[$i-1]==='E')
					&& ($i<2 || !preg_match('/\w/',$sql[$i-2]))){$escapes=true;}
			}
			$j=$i+1;
			$closed=false;
			while($j<$len){
				if($escapes && $sql[$j]==='\\'){$j+=2;continue;}
				if($sql[$j]===$close){
					//a doubled quote is an escaped quote
					if($j+1<$len && $sql[$j+1]===$close){$j+=2;continue;}
					$closed=true;
					$j++;
					break;
				}
				$j++;
			}
			if($j>$len){$j=$len;}
			if(!$closed){$problems[]="Line {$line($i)}: unterminated {$c} quote";}
			if($isname){
				//keep one placeholder character in code so that SELECT "x" still has a column
				$blank($code,$i,$j);
				$code[$i]='x';
				$names[$i]=' ';
				if($closed){$names[$j-1]=' ';}
			}
			else{
				$blank($code,$i,$j);
				$blank($names,$i,$j);
			}
			$i=$j;
			continue;
		}
		$i++;
	}
	return array('code'=>$code,'names'=>$names,'problems'=>$problems);
}
//---------- begin function aisqlLint ----------
/**
* @describe checks that a string is a single read-only statement. This is a guardrail: the real boundary is a
*	read-only database login.
* @param sql string
* @param dbtype string - config.xml dbtype
* @return array - ok (bool), problems (array of strings), sql (the statement to run: comments before it and the
*	trailing semicolon removed)
* @usage $check=aisqlLint($sql,$db['dbtype']); if(!$check['ok']){echo implode(', ',$check['problems']);}
*/
function aisqlLint($sql,$dbtype){
	$type=aisqlNormType($dbtype);
	$sql=(string)$sql;
	$fail=function($msg){return array('ok'=>false,'problems'=>array($msg),'sql'=>'');};
	if(strpos($sql,"\0")!==false){return $fail('The query contains a null byte');}
	if(!strlen(trim($sql))){return $fail('No query given');}
	if(strlen($sql)>200000){return $fail('The query is too long (200,000 characters max)');}
	//the duckdb router in dbQueryResults() is triggered by this leading comment
	if(preg_match('/^\s*--\s*duckdb/i',$sql)){return $fail('The -- duckdb directive is not allowed');}
	$scan=aisqlScan($sql,$type);
	if(count($scan['problems'])){return array('ok'=>false,'problems'=>$scan['problems'],'sql'=>'');}
	$code=$scan['code'];
	$names=$scan['names'];
	$problems=array();
	$lineof=function($pos) use ($sql){return substr_count(substr($sql,0,$pos),"\n")+1;};
	//one statement only: a semicolon may only be followed by whitespace and comments
	$end=strlen($sql);
	$semi=strpos($code,';');
	if($semi!==false){
		if(strlen(trim(substr($code,$semi),"; \t\r\n"))){
			$problems[]="Line {$lineof($semi)}: only one statement is allowed";
		}
		$end=$semi;
	}
	//start of the statement
	$start=strspn($code," \t\r\n\f\v");
	$body=substr($code,$start);
	//SHOW and DESCRIBE {table} read the schema. DESCRIBE also accepts a statement in MySQL, so only a name may follow it
	$one=rtrim(substr($sql,$start,$end-$start));
	if(!count($problems) && in_array($type,array('mysql','postgres','snowflake'))
		&& (preg_match('/^(describe|desc)\s+[\w\.\$`"]+$/i',$one) || preg_match('/^show\s+(create\s+(table|view)\s+[\w\.\$`"]+|(?!create\b)[^;]+)$/i',$one))){
		return array('ok'=>true,'problems'=>array(),'sql'=>$one);
	}
	if(!preg_match('/^[\(\s]*(select|with|explain)\b/i',$body,$m)){
		$problems[]='Only read-only queries are allowed (SELECT, WITH, EXPLAIN SELECT, SHOW, DESCRIBE)';
	}
	elseif(strtolower($m[1])=='explain'){
		if(preg_match('/\banaly[sz]e\b/i',$body)){$problems[]='EXPLAIN ANALYZE runs the statement and is not allowed';}
		if(!preg_match('/^[\(\s]*explain\b(?:\s+query\s+plan|\s+plan\s+for|\s+using\s+\w+|\s+verbose|\s+format\s*=\s*\w+|\s*\([^\)]*\))*[\(\s]*(select|with)\b/i',$body)){
			$problems[]='EXPLAIN is only allowed for SELECT and WITH queries';
		}
	}
	if($type=='ctree' && preg_match('/^\s*with\b/i',$body)){$problems[]='c-tree does not support WITH';}
	//parentheses
	$depth=0;
	for($i=0,$len=strlen($code);$i<$len;$i++){
		if($code[$i]==='('){$depth++;}
		elseif($code[$i]===')'){
			$depth--;
			if($depth<0){$problems[]="Line {$lineof($i)}: unmatched )";break;}
		}
	}
	if($depth>0){$problems[]='Missing )';}
	//words that change data, structure or server state
	$words='insert|update|delete|merge|upsert|truncate|drop|create|alter|grant|revoke|call|exec|execute|into|outfile|dumpfile|attach|detach|pragma|shutdown|kill|vacuum|reindex';
	//mssql runs several statements without a semicolon between them
	if($type=='mssql'){$words.='|declare|begin|commit|rollback|set|use|dbcc|backup|restore|bulk|reconfigure|waitfor|deny|go';}
	if(preg_match_all('/(?<![\w\$\.\@\:])('.$words.')(?![\w\$])/i',$code,$found,PREG_OFFSET_CAPTURE)){
		foreach($found[1] as $hit){
			$problems[]="Line {$lineof($hit[1])}: {$hit[0]} is not allowed (quote it if it is a column name)";
		}
	}
	if(preg_match('/\bfor\s+(share|no\s+key\s+update|key\s+share)\b|\block\s+in\s+share\s+mode\b/i',$code,$lm,PREG_OFFSET_CAPTURE)){
		$problems[]="Line {$lineof($lm[0][1])}: row locking is not allowed";
	}
	//functions that read files, reach other servers, run SQL from a string or change server state
	$funcs='pg_read_file|pg_read_binary_file|pg_ls_\w+|pg_stat_file|pg_terminate_backend|pg_cancel_backend|pg_reload_conf|pg_rotate_logfile'
		.'|pg_switch_\w+|pg_create_\w+|pg_drop_\w+|pg_(?:try_)?advisory\w*|pg_promote|pg_notify|pg_sleep\w*|lo_\w+|dblink\w*|set_config|setval|nextval'
		.'|query_to_xml\w*|table_to_xml\w*|schema_to_xml\w*|database_to_xml\w*|cursor_to_xml\w*|load_file|load_extension|sleep|benchmark'
		.'|get_lock|release_lock|release_all_locks|master_pos_wait|openrowset|openquery|opendatasource|xp_\w+|sp_\w+|readfile|writefile'
		.'|fts3_tokenizer|sys_exec|sys_eval|system\$\w+|httpuritype';
	if(preg_match_all('/(?<![\w\$])('.$funcs.')\s*\(/i',$names,$found,PREG_OFFSET_CAPTURE)){
		foreach($found[1] as $hit){
			$problems[]="Line {$lineof($hit[1])}: the function {$hit[0]} is not allowed";
		}
	}
	if(preg_match('/(?<![\w\$])((?:dbms|utl)_\w+)\s*\./i',$names,$pm,PREG_OFFSET_CAPTURE)){
		$problems[]="Line {$lineof($pm[1][1])}: the package {$pm[1][0]} is not allowed";
	}
	//escaped identifiers and custom quoting would hide names from the checks above
	if($type=='postgres' && preg_match('/(?<![\w])u&\s*["\']/i',$sql)){$problems[]='U& escaped identifiers and strings are not allowed';}
	if($type=='oracle' && preg_match('/(?<![\w])n?q\'/i',$code.$sql)){$problems[]="q'...' quoting is not allowed";}
	$problems=array_values(array_unique($problems));
	return array(
		'ok'=>count($problems)==0,
		'problems'=>$problems,
		'sql'=>count($problems)?'':rtrim(substr($sql,$start,$end-$start))
	);
}
//---------- begin function aisqlUser ----------
/**
* @describe the admin a read-only SQL key belongs to
* @param key string - "readsql" token
* @return array|null - user record, or null when the key is not valid here
* @usage $rec=aisqlUser($key);
*/
function aisqlUser($key){
	$rec=userTokenUser($key,'readsql');
	if(!isset($rec['_id'])){return null;}
	if(isset($rec['active']) && $rec['active']!=1){return null;}
	if(!isset($rec['utype']) || (string)$rec['utype']!=='0'){return null;}
	return $rec;
}
//---------- begin function aisqlRun ----------
/**
* @describe runs one read-only query. Also accepts: tables, fld {table}, idx {table} and ddl {table}
* @param db string - connection name in config.xml
* @param sql string
* @param timeout int - seconds, enforced by MySQL/MariaDB and Postgres
* @return array - rows (array of records), error (string, blank on success)
* @usage $run=aisqlRun('localdb','select count(*) c from _pages'); if(strlen($run['error'])){...}
*/
function aisqlRun($db,$sql,$timeout=120){
	global $DATABASE;
	$fail=function($error){return array('rows'=>array(),'error'=>$error);};
	if(!isset($DATABASE[$db]['dbtype'])){return $fail("Database '{$db}' not found");}
	unset($DATABASE['_last_'],$DATABASE['_lastquery']);
	$sql=trim((string)$sql);
	if(preg_match('/^ddl ([\w\.\$]+)$/i',$sql,$m)){
		$ddl=dbGetTableDDL($db,$m[1]);
		return array('rows'=>array(array('ddl'=>is_string($ddl)?$ddl:json_encode($ddl))),'error'=>'');
	}
	$params=array();
	if(!preg_match('/^(tables|(fld|idx) [\w\.\$]+)$/i',$sql)){
		$check=aisqlLint($sql,$DATABASE[$db]['dbtype']);
		if(!$check['ok']){return $fail('Refused: '.implode('; ',$check['problems']));}
		$sql=$check['sql'];
		$timeout=max(1,(int)$timeout);
		$ms=$timeout*1000;
		//these go in the same call as the query because the drivers open a new connection for every call
		switch(aisqlNormType($DATABASE[$db]['dbtype'])){
			case 'mysql':
				//MySQL runs the first comment and MariaDB the second
				$sql="SET @wasql_ro=1 /*!50708 , SESSION max_execution_time={$ms} */ /*M!100101 , SESSION max_statement_time={$timeout} */; START TRANSACTION READ ONLY; {$sql}";
				$params['-multi']=1;
			break;
			case 'postgres':
				$sql="SET statement_timeout = {$ms}; SET TRANSACTION READ ONLY; {$sql}";
			break;
		}
	}
	$rows=dbQueryResults($db,$sql,$params);
	//a failed SELECT comes back as an empty array, the same as no rows
	$error=is_string($rows)?$rows:(is_array($rows) && count($rows)?'':(string)dbLastError());
	//end the read-only transaction, or its locks would block a later ALTER or DROP until this request ends
	if(isset($params['-multi'])){
		global $dbh_mysql;
		if($dbh_mysql instanceof mysqli){
			try{mysqli_rollback($dbh_mysql);}
			catch(Throwable $e){}
		}
	}
	return array('rows'=>is_array($rows)?$rows:array(),'error'=>trim($error));
}
?>
