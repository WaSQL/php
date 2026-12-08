<?php
loadExtras('translate');
//---------- begin function sqlpromptQueryResults ----------
/**
* @describe Runs a SQL Prompt query, routing through the persistent Groovy/JDBC
*	server when the database is flagged groovy="1" in config.xml, otherwise
*	using the standard dbQueryResults (ODBC) path. Drop-in for dbQueryResults.
* @param dbname string - database name as configured in config.xml
* @param query string - SQL query
* @param params array [optional] - passed through to the underlying function
* @return array|string - records on success, error string on failure
* @usage $recs=sqlpromptQueryResults($db['name'],$sql);
*/
function sqlpromptQueryResults($dbname,$query,$params=array()){
	global $DATABASE;
	if(isset($DATABASE[$dbname]['groovy']) && $DATABASE[$dbname]['groovy']==1){
		return dbGroovyQueryResults($dbname,$query,$params);
	}
	return dbQueryResults($dbname,$query,$params);
}
//---------- begin function sqlpromptRequestText ----------
/**
* @describe Returns a SQL/code text field from $_REQUEST exactly as sent. Backslashes are only un-doubled
*	(stripslashes) when the client says it doubled them by sending bs_escaped=1 - dasql.py does, so it works
*	against both this and older cores that always stripslashes(). The browser UI does not, so a backslash in
*	SQL (regex, E'\n', LIKE escapes) now survives instead of being silently eaten.
* @param key string - $_REQUEST key (sql_full, sql_select, code_full)
* @return string
* @usage $sql_full=sqlpromptRequestText('sql_full');
*/
function sqlpromptRequestText($key){
	if(!isset($_REQUEST[$key]) || !is_string($_REQUEST[$key])){return '';}
	if(isset($_REQUEST['bs_escaped']) && (int)$_REQUEST['bs_escaped']==1){
		return stripslashes($_REQUEST[$key]);
	}
	return $_REQUEST[$key];
}
//---------- begin function sqlpromptSplitStatements ----------
/**
* @describe Splits SQL on statement-ending semicolons, ignoring a ; inside quotes ('..', "..", `..`, [..]),
*	-- line comments, block comments, and postgres dollar-quoted bodies ($$..$$, $tag$..$tag$).
*	Returns segments WITHOUT the ; like preg_split('/;/') did, so segment N starts at the sum of the earlier
*	segment lengths plus one per earlier ; - callers mapping a cursor position must add that 1.
* @param sql string
* @return array - list of statement strings
* @usage $queries=sqlpromptSplitStatements($sql_full);
*/
function sqlpromptSplitStatements($sql){
	$sql=(string)$sql;
	$len=strlen($sql);
	$parts=array();
	$start=0;
	$i=0;
	while($i < $len){
		$ch=$sql[$i];
		$next=($i+1 < $len) ? $sql[$i+1] : '';
		//line comment: -- (not #, which is an operator in postgres: jsonb #> and #>>)
		if($ch=='-' && $next=='-'){
			$eol=strpos($sql,"\n",$i);
			$i=($eol===false) ? $len : $eol+1;
			continue;
		}
		//block comment
		if($ch=='/' && $next=='*'){
			$close=strpos($sql,'*'.'/',$i+2);
			$i=($close===false) ? $len : $close+2;
			continue;
		}
		//quoted strings / identifiers - a doubled closing quote is an escaped quote
		if($ch=="'" || $ch=='"' || $ch=='`' || $ch=='['){
			$q=($ch=='[') ? ']' : $ch;
			$i++;
			while($i < $len){
				if($sql[$i]=='\\' && $q!=']' && $q!='`'){$i+=2;continue;}
				if($sql[$i]==$q){
					if($q!=']' && $i+1 < $len && $sql[$i+1]==$q){$i+=2;continue;}
					break;
				}
				$i++;
			}
			$i++;
			continue;
		}
		//postgres dollar quote: $$ or $tag$
		if($ch=='$' && preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/',$sql,$m,0,$i)){
			$tag=$m[0];
			$close=strpos($sql,$tag,$i+strlen($tag));
			$i=($close===false) ? $len : $close+strlen($tag);
			continue;
		}
		if($ch==';'){
			$parts[]=substr($sql,$start,$i-$start);
			$start=$i+1;
		}
		$i++;
	}
	$parts[]=(string)substr($sql,$start);
	return $parts;
}
//---------- begin function sqlpromptTestConnection ----------
/**
* @describe Tests whether a configured database connection is reachable by running a trivial
*	query and timing it. A failed db* read returns an empty array (not an error string), so
*	dbLastError() is checked afterward to tell a failure from a genuine result.
* @param dbname string - database name as configured in config.xml
* @return array - ['db'=>name,'dbtype'=>string,'dbhost'=>string,'ok'=>bool,'ms'=>int,'error'=>string,'skipped'=>bool]
* @usage $res=sqlpromptTestConnection('mydb');
*/
function sqlpromptTestConnection($dbname){
	global $DATABASE;
	$res=array('db'=>$dbname,'ok'=>false,'ms'=>0,'error'=>'','skipped'=>false);
	if(!isset($DATABASE[$dbname])){
		$res['error']='Unknown database';
		return $res;
	}
	$type=strtolower($DATABASE[$dbname]['dbtype']);
	$res['dbtype']=$type;
	$res['dbhost']=isset($DATABASE[$dbname]['dbhost'])?$DATABASE[$dbname]['dbhost']:'';
	switch($type){
		case 'oracle':$sql='SELECT 1 FROM DUAL';break;
		case 'hana':$sql='SELECT 1 FROM DUMMY';break;
		case 'db2':case 'ibm':$sql='SELECT 1 FROM sysibm.sysdummy1';break;
		case 'firebird':$sql='SELECT 1 FROM RDB$DATABASE';break;
		case 'memgraph':$sql='RETURN 1 AS ok';break;
		case 'msaccess':case 'msexcel':case 'mscsv':
			//file-based ODBC sources: no FROM-less SELECT, so verify the file/folder then list its tables
			$path=isset($DATABASE[$dbname]['dbname'])?$DATABASE[$dbname]['dbname']:'';
			$res['dbhost']=$path;
			$start=microtime(true);
			if($type=='mscsv'){$found=is_dir($path);}
			else{$found=is_file($path);}
			if(!$found){
				$res['error']='Not found: '.$path;
			}
			else{
				$tables=dbGetTables($dbname);
				$err=dbLastError();
				if(strlen($err)){$res['error']=$err;}
				else{$res['ok']=true;}
			}
			$res['ms']=(int)round((microtime(true)-$start)*1000);
			return $res;
		break;
		case 'elastic':case 'splunk':case 'gigya':case 'ccv2':
			//REST APIs, not SQL - a query could fail on a healthy service, so no generic ping
			$res['skipped']=true;
			$res['error']='Not tested ('.$type.' is a REST API)';
			return $res;
		break;
		default:$sql='SELECT 1 AS ok';break;
	}
	$start=microtime(true);
	//sqlpromptQueryResults routes groovy="1" databases through the Groovy server; its default 300s timeout is too long for a health check (18s stays under the 20s checkdbs allows per database)
	$recs=sqlpromptQueryResults($dbname,$sql,array('-timeout'=>18));
	$res['ms']=(int)round((microtime(true)-$start)*1000);
	if(is_string($recs) && strlen($recs)){
		$res['error']=$recs;
	}
	elseif(!is_array($recs) || !count($recs)){
		$err=dbLastError();
		$res['error']=strlen($err)?$err:'No result returned';
	}
	else{$res['ok']=true;}
	return $res;
}
//---------- begin function sqlpromptCheckDbsParseArgs ----------
/**
* @describe Parses the arguments after the checkdbs keyword into a status filter and attribute filters.
*	Bare words fail/failed/ok select the result to keep; attribute=value pairs limit which databases are tested.
* @param str string - i.e. "fail dbtype=ctree,mssql dbhost=*.doterra.net"
* @return array - ['status'=>'failed'|'ok'|'','filters'=>[attribute=>value,...]]
* @usage $args=sqlpromptCheckDbsParseArgs('fail dbtype=ctree');
*/
function sqlpromptCheckDbsParseArgs($str){
	$out=array('status'=>'','filters'=>array());
	$str=trim($str);
	if(!strlen($str)){return $out;}
	if(preg_match_all('/([A-Za-z0-9_\-]+)\s*=\s*("[^"]*"|\'[^\']*\'|\S+)/',$str,$ms,PREG_SET_ORDER)){
		foreach($ms as $m){
			$out['filters'][strtolower($m[1])]=trim($m[2],'"\'');
		}
		$str=preg_replace('/([A-Za-z0-9_\-]+)\s*=\s*("[^"]*"|\'[^\']*\'|\S+)/','',$str);
	}
	foreach(preg_split('/\s+/',strtolower(trim($str))) as $word){
		if($word=='fail' || $word=='failed'){$out['status']='failed';}
		elseif($word=='ok'){$out['status']='ok';}
	}
	return $out;
}
//---------- begin function sqlpromptCheckDbs ----------
/**
* @describe Tests every database connection the current user can see (same tab/access rules as the SQL Prompt)
*	and returns one row per database. Runs the checks in parallel by calling this page's own
*	func=ping endpoint over loopback (cURL multi), forwarding the caller's session cookie and auth
*	params so it works from the browser and from dasql alike. Closes the session before the requests
*	go out so the pings are not serialized behind the session lock.
* @param filters array [optional] - attribute=>value pairs a database's config must match to be tested (case-insensitive,
*	comma list = any of, * wildcards allowed). Password attributes cannot be filtered on.
* @param timeout int [optional] - seconds to wait for each database before calling it timed out. Default 20
* @param parallel int [optional] - how many databases to test at once. Default 8
* @return array - rows of name,dbtype,dbhost,connection_status,ms sorted by dbtype,name
* @usage $recs=sqlpromptCheckDbs();
*/
function sqlpromptCheckDbs($filters=array(),$timeout=20,$parallel=8){
	global $DATABASE;
	global $CONFIG;
	global $USER;
	set_time_limit(600);
	$showtabs=array();
	if(isset($CONFIG['sql_prompt_dbs']) && strlen($CONFIG['sql_prompt_dbs'])){
		$showtabs=preg_split('/[\:\,]+/',$CONFIG['sql_prompt_dbs']);
	}
	elseif(isset($CONFIG['databases']) && strlen($CONFIG['databases'])){
		$showtabs=preg_split('/[\:\,]+/',$CONFIG['databases']);
	}
	$names=array();
	foreach($DATABASE as $d=>$cdb){
		if(!is_array($cdb) || !isset($cdb['dbtype']) || $d=='_lastquery'){continue;}
		//api connections are not databases - nothing to test
		if(strtolower($cdb['dbtype'])=='api'){continue;}
		if(count($showtabs) && !in_array($d,$showtabs) && $CONFIG['database'] != $d){continue;}
		if(isset($cdb['access']) && strtolower($cdb['access']) != 'all'){
			$access_users=preg_split('/\,/',strtolower($cdb['access']));
			if(!in_array($USER['username'],$access_users)){continue;}
		}
		$match=true;
		foreach($filters as $attr=>$want){
			if(stripos($attr,'pass')!==false){continue;} //never let a filter probe secrets
			$have=isset($cdb[$attr])?strtolower((string)$cdb[$attr]):null;
			$hit=false;
			foreach(preg_split('/\,/',strtolower($want)) as $pattern){
				if($have !== null && fnmatch(trim($pattern),$have)){$hit=true;break;}
			}
			if(!$hit){$match=false;break;}
		}
		if(!$match){continue;}
		$names[]=$d;
	}
	//build the loopback request
	$host=preg_replace('/\:\d+$/','',$_SERVER['HTTP_HOST']);
	$port=(int)$_SERVER['SERVER_PORT'];
	$https=(!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS'])!='off') || $port==443;
	$base=($https?'https':'http')."://{$host}:{$port}/php/admin.php";
	$cookies=array();
	foreach($_COOKIE as $k=>$v){$cookies[]=$k.'='.rawurlencode($v);}
	if(session_id() != '' && !isset($_COOKIE[session_name()])){$cookies[]=session_name().'='.session_id();}
	$auth=array();
	foreach(array('_auth','apikey','_tauth') as $k){
		if(isset($_REQUEST[$k])){$auth[$k]=$_REQUEST[$k];}
	}
	session_write_close(); //release the session lock or the parallel pings would queue behind this request
	$results=array();
	$mh=curl_multi_init();
	$queue=$names;
	$active=array();
	$start=function($name) use ($base,$host,$port,$cookies,$auth,$timeout,$mh,&$active){
		$q=array_merge(array('_menu'=>'sqlprompt','func'=>'ping','AjaxRequestUniqueId'=>1,'dbname'=>$name),$auth);
		$ch=curl_init($base.'?'.http_build_query($q));
		curl_setopt_array($ch,array(
			CURLOPT_RETURNTRANSFER=>true,
			CURLOPT_TIMEOUT=>$timeout,
			CURLOPT_CONNECTTIMEOUT=>3,
			CURLOPT_SSL_VERIFYPEER=>false,
			CURLOPT_SSL_VERIFYHOST=>0,
			CURLOPT_RESOLVE=>array("{$host}:{$port}:127.0.0.1"),
			CURLOPT_COOKIE=>implode('; ',$cookies)
		));
		curl_multi_add_handle($mh,$ch);
		$active[(int)$ch]=array('ch'=>$ch,'name'=>$name);
	};
	while(count($queue) || count($active)){
		while(count($queue) && count($active) < $parallel){
			$start(array_shift($queue));
		}
		curl_multi_exec($mh,$running);
		curl_multi_select($mh,0.5);
		while($info=curl_multi_info_read($mh)){
			$ch=$info['handle'];
			$name=$active[(int)$ch]['name'];
			$body=curl_multi_getcontent($ch);
			$res=json_decode($body,true);
			if(!is_array($res)){
				$err=curl_errno($ch)==28?"Timed out after {$timeout}s":(curl_error($ch)?curl_error($ch):'Unexpected response: '.substr(trim(strip_tags($body)),0,150));
				$res=array('ok'=>false,'skipped'=>false,'ms'=>$timeout*1000,'error'=>$err);
			}
			$results[$name]=$res;
			curl_multi_remove_handle($mh,$ch);
			if(PHP_VERSION_ID < 80000){curl_close($ch);}
			unset($active[(int)$ch]);
		}
	}
	curl_multi_close($mh);
	$recs=array();
	foreach($names as $name){
		$r=$results[$name];
		$status=!empty($r['skipped'])?'skipped':(!empty($r['ok'])?'ok':'failed: '.(isset($r['error'])?$r['error']:'unknown'));
		$recs[]=array(
			'name'=>$name,
			'dbtype'=>strtolower($DATABASE[$name]['dbtype']),
			'dbhost'=>isset($r['dbhost']) && strlen($r['dbhost'])?$r['dbhost']:(isset($DATABASE[$name]['dbhost'])?$DATABASE[$name]['dbhost']:$DATABASE[$name]['dbname']),
			'connection_status'=>$status,
			'ms'=>!empty($r['skipped'])?'':(int)$r['ms']
		);
	}
	usort($recs,function($a,$b){
		$c=strcmp($a['dbtype'],$b['dbtype']);
		return $c?$c:strcmp($a['name'],$b['name']);
	});
	return $recs;
}
function sqlpromptHTMLHead($title=''){
	$cssfile=$_SERVER['REQUEST_SCHEME'].'://'.$_SERVER['HTTP_HOST'].minifyCssFile('wacss,bulma');
	$jsfile=$_SERVER['REQUEST_SCHEME'].'://'.$_SERVER['HTTP_HOST'].minifyJsFile('wacss,bulma');
	return <<<ENDOFHTML
<!DOCTYPE HTML>
<html lang="en">
<head>
	<meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
	<meta http-equiv="X-UA-Compatible" content="IE=edge" />
	<title>{$title}</title>
	<meta name="SKYPE_TOOLBAR" content="SKYPE_TOOLBAR_PARSER_COMPATIBLE" />
	<meta name="viewport" content="width=device-width, initial-scale=1.0" />
	<link type="text/css" rel="stylesheet" href="{$cssfile}" />
  	<script type="text/javascript" src="{$jsfile}"></script>
</head>
<body>
	<div class="container">
ENDOFHTML;
}

function sqlpromptShowHistory($dbname){
	global $CONFIG;
	$CONFIG['paging']=20;
	global $USER;
	$opts=array(
		'-tableclass'=>'wacss_table striped bordered condensed',
		'-table'=>'_queries',
		'-action'=>'/php/admin.php',
		'-onsubmit'=>"return pagingSubmit(this,'show_history_list');",
		'setprocessing'=>0,
		'_menu'=>'sqlprompt',
		'-searchfields'=>'query',
		'-searchopers'=>'ct',
		'func'=>'show_history_list',
		'db'=>$dbname,
		'-listfields'=>'_cdate,query,row_count,filename,filesize,exported',
		'-where'=>"user_id={$USER['_id']} AND tablename = 'DB:{$dbname}'",
		'_cdate_class'=>'w_small w_nowrap',
		'query_class'=>'w_small w_pre',
		'-order'=>'_id desc',
		'row_count_options'=>array(
			'class'=>'align-right',
			'number_format'=>0,
			'displayname'=>'Rows'
		),
		'filename_options'=>array(
			'class'=>'align-right w_nowrap',
			'displayname'=>'File'
		),
		'filesize_options'=>array(
			'class'=>'align-right w_nowrap',
			'displayname'=>'Size'
		),
		'exported_options'=>array(
			'class'=>'align-right',
			'number_format'=>0
		),
		'-results_eval'=>'sqlpromptShowHistoryEx',
		'-results_eval_params'=>$dbname
	);
	return databaseListRecords($opts);
}
function sqlpromptShowHistoryEx($recs,$dbname){
	$tpath=getWasqlPath('php/temp');
	foreach($recs as $i=>$rec){
		$rec['query']=trim($rec['query']);
		$recs[$i]['query']=<<<ENDOFQUERY
<div style="max-height:60px;overflow:auto;" class="w_small w_gray w_pre w_pointer" title="load query" onclick="sqlpromptSetValue(this.innerText);return wacss.centerpopClose();">{$rec['query']}</div>
ENDOFQUERY;
		$afile="{$tpath}/{$rec['filename']}";
		if(file_exists($afile) && !is_dir($afile)){
			$size=filesize($afile);
			$recs[$i]['filesize']=verboseSize($size);
			$recs[$i]['filename']=<<<ENDOFLINK
<div class="w_small w_gray w_nowrap"><a title="download {$rec['filename']}" href="/php/temp/{$rec['filename']}"><span class="icon-download"></span> download</a></div>
ENDOFLINK;

		}
		else{
			$recs[$i]['filename']='';
		}
	}
	return $recs;
}
//---------- begin function sqlpromptGetTables ----------
/**
* @describe returns the table list for the SQL Prompt side panel (cached 1 minute).
*	An empty result is never served from cache: it is re-fetched live so that
*	$sqlprompt_tables_notice explains WHY the list is empty (an error, or a diagnosis).
* @param dbname string - database name from config.xml; blank = the site database
* @return array - table names
* @usage $tables=sqlpromptGetTables($db['name']);
*/
function sqlpromptGetTables(string $dbname=''){
	global $sqlprompt_tables_notice;
	$sqlprompt_tables_notice='';
	$schema=commonCoalesce($_REQUEST['schema'],'');
	//cache for 1 minute
	$tables=getStoredValue(
	    function() use ($dbname, $schema) {
	        return sqlpromptGetTablesLive($dbname, $schema);
	    },
	    false,
	    0.0166
	);
	//empty list: run it live (uncached) so the notice gets set for this request
	if(!is_array($tables) || !count($tables)){
		$tables=sqlpromptGetTablesLive($dbname, $schema);
	}
	return $tables;
}
//---------- begin function sqlpromptGetTablesLive ----------
/**
* @describe fetches the table list for the SQL Prompt side panel. On failure or an
*	empty list it sets the global $sqlprompt_tables_notice to the error / diagnosis
*	and returns an empty array (never an error string).
* @param dbname string - database name from config.xml; blank = the site database
* @param schema string - optional schema override
* @return array - table names
* @usage $tables=sqlpromptGetTablesLive('mydb');
*/
function sqlpromptGetTablesLive($dbname='',$schema=''){
	global $CONFIG;
	global $DATABASE;
	global $sqlprompt_tables_notice;
	$sqlprompt_tables_notice='';
	//clear any error left by an earlier db call this request so dbLastError() below is ours
	dbSetLast(array('error'=>''));
	if(strlen($dbname)){
		if(strlen($schema)){
			$DATABASE[$dbname]['dbschema']=$schema;
		}
		$tables=dbGetTables($dbname);
	}
	else{
		$tables=getDBTables();
	}
	//groovy metadata returns an error STRING on failure; native drivers return [] and record dbLastError()
	if(!is_array($tables)){
		$sqlprompt_tables_notice=is_string($tables) && strlen($tables)?$tables:'Unable to list tables (no error returned)';
		return array();
	}
	if(!count($tables)){
		$err=dbLastError();
		$sqlprompt_tables_notice=strlen($err)?$err:sqlpromptDiagnoseNoTables($dbname);
		return array();
	}
	if(isset($CONFIG['sqlprompt_tables'])){
		if(!is_array($CONFIG['sqlprompt_tables'])){
			$CONFIG['sqlprompt_tables']=preg_split('/\,/',$CONFIG['sqlprompt_tables']);
		}
		foreach($tables as $i=>$table){
			if(!in_array($table,$CONFIG['sqlprompt_tables'])){
				unset($tables[$i]);
			}
		}
	}
	if(isset($CONFIG['sqlprompt_tables_filter'])){
		if(!is_array($CONFIG['sqlprompt_tables_filter'])){
			$CONFIG['sqlprompt_tables_filter']=preg_split('/\,/',$CONFIG['sqlprompt_tables_filter']);
		}
		//echo printValue($CONFIG['sqlprompt_tables_filter']);
		foreach($tables as $i=>$table){
			$found=0;
			foreach($CONFIG['sqlprompt_tables_filter'] as $filter){
				if(stringContains($table,$filter)){$found+=1;}
			}
			if($found==0){
				unset($tables[$i]);
			}
		}
	}
	$CONFIG['sqlprompt_tables_hide_wasql']=1;
	if(isset($CONFIG['sqlprompt_tables_hide_wasql'])){
		foreach($tables as $i=>$table){
			if(stringBeginsWith($table,'_')){
				unset($tables[$i]);
			}
		}
	}
	return $tables;
}
//---------- begin function sqlpromptDiagnoseNoTables ----------
/**
* @describe explains why a database that connected without error returned no tables.
*	For ctree it inspects the admin.systables catalog: a database holding only the
*	built-in system tables (tbltype S) means the data files are not linked into this
*	SQL database (or dbname points at the wrong one).
* @param dbname string - database name from config.xml
* @return string - human-readable diagnosis
* @usage $why=sqlpromptDiagnoseNoTables('cmm1_ctree03_groovy');
*/
function sqlpromptDiagnoseNoTables($dbname=''){
	global $DATABASE;
	global $CONFIG;
	$db=strlen($dbname) && isset($DATABASE[$dbname])?$DATABASE[$dbname]:$CONFIG;
	$dbtype=isset($db['dbtype'])?strtolower($db['dbtype']):'';
	$where=(isset($db['dbname'])?$db['dbname']:$dbname).(isset($db['dbhost'])?" on {$db['dbhost']}":'');
	$msg="Connected to {$where} without error, but no tables were returned.";
	switch($dbtype){
		case 'ctree':
			$recs=dbQueryResults($dbname,"SELECT tbltype, count(*) AS cnt FROM admin.systables GROUP BY tbltype");
			if(!is_array($recs)){
				return $msg.' Catalog check failed: '.(is_string($recs)?$recs:'unknown error');
			}
			if(!count($recs)){
				$err=dbLastError();
				return $msg.' Catalog check failed: '.(strlen($err)?$err:'admin.systables returned no rows');
			}
			$system=0;
			$user=0;
			foreach($recs as $rec){
				if(strtoupper(trim($rec['tbltype']))=='S'){$system+=(int)$rec['cnt'];}
				else{$user+=(int)$rec['cnt'];}
			}
			if($user==0){
				return $msg." The catalog has {$system} system tables and 0 user tables: the data files are not linked into this SQL database, or dbname should name a different database.";
			}
			return $msg." The catalog lists {$user} user tables, so the table listing itself is failing - check the logs.";
		break;
	}
	return $msg.' Check that dbname/dbschema point at the right database and that this user can see its tables.';
}
//---------- begin function sqlpromptTablesNotice ----------
/**
* @describe renders the reason the table list is empty (set by sqlpromptGetTablesLive), or '' when there is none
* @return string - HTML notice
* @usage echo sqlpromptTablesNotice();
*/
function sqlpromptTablesNotice(){
	global $sqlprompt_tables_notice;
	if(!is_string($sqlprompt_tables_notice) || !strlen($sqlprompt_tables_notice)){return '';}
	$msg=encodeHtml($sqlprompt_tables_notice);
	return '<div class="w_smaller" style="margin:5px 5px 5px 0;padding:6px 8px;border-left:3px solid #d9534f;background:rgba(217,83,79,0.08);white-space:normal;"><span class="icon-warning"></span> '.$msg.'</div>';
}
function sqlpromtFormatSQL($query){
	//format is messing up fields like updated_date and lastupdated so lets skip it for not
	return $query;
	$query=strtolower($query);
	$query=str_replace("\"",'',$query);
	$query=preg_replace('/\,/',','.PHP_EOL,$query);
	$query=preg_replace('/\,[\r\n]{0,2}([0-9])/is',',\1',$query);
	$start_keywords = array(
		'create table','create or replace table','create column table','create or replace column table','create view','create or replace view',
		"select", "from", "where", "order by", "group by", "insert into", "update"
	);
	$middle_keywords = array(
		'as','on','not','null','primary key',"delete","merge",
		"select", "from", "where", "order by", "group by", "insert into", "update"
	);
	$newlinewords=array(
		'from','order by','group by'
	);
	foreach ($keywords as $keyword) {
		if (preg_match("/($keyword *)/is", $query, $matches)) {
			$newval=strtoupper($matches[1]);
			if(in_array($keyword,$newlinewords)){$newval.=PHP_EOL;}
	  		$query = str_replace($matches[1], $newval, $query);
		}
	}
	$lines=preg_split('/[\r\n]/',$query);
	foreach($lines as $i=>$line){
		$line=trim($line);
		if(!strlen($line)){unset($lines[$i]);continue;}
		if(stringEndsWith($line,',')){
			$lines[$i]="\t{$line}";
		}
	}
	$query=implode(PHP_EOL,$lines);
	return trim($query);
}
function sqlpromptShowlist($recs,$listopts=array()){
	$opts=array(
		'-list'=>$recs,
		'-tableclass'=>'wacss_table bordered striped responsive',
		'-hidesearch'=>1,
		'-sorting'=>1
	);
	if(is_array($listopts) && count($listopts)){
		foreach($listopts as $k=>$v){
			$opts[$k]=$v;
		}
	}
	//unset($opts['-list']);echo printValue($opts);exit;
	return databaseListRecords($opts);
}
function sqlpromptListRecords($table,$listopts=array()){
	$opts=array(
		'-table'=>$table,
		'-tableclass'=>'wacss_table bordered striped responsive',
		'-sorting'=>1,
		'-export'=>1,
		'-onsubmit'=>"return pagingSubmit(this,'sqlprompt_results');",
		'_menu'=>'sqlprompt',
		'setprocessing'=>0,
		'func'=>'list_records',
		'db'=>$_SESSION['db']['name'],
		'table'=>$table
	);
	if(is_array($listopts) && count($listopts)){
		foreach($listopts as $k=>$v){
			$opts[$k]=$v;
		}
	}
	//return printValue($_SESSION['db']).printValue($opts);
	return dbListRecords($_SESSION['db']['name'],$opts);
}
function sqlpromptCaptureFirstRows($rec,$max=30){
	global $recs;
	global $sqlpromptCaptureFirstRows_count;
	$sqlpromptCaptureFirstRows_count+=1;
	if(count($recs) < $max){
		$recs[]=$rec;
	}
	return;
}
function sqlpromptListResults($recs,$listopts=array()){
	global $db;
	if(!is_array($recs)){
		if(strlen($recs)){return $recs;}
		return translateText('No Results','',1);
	}
	if(!count($recs)){
		return translateText('No Results','',1);
	}
	$opts=array(
		'-hidesearch'=>1,
		'-tableclass'=>'wacss_table striped bordered condensed responsive'
	);
	if(is_array($listopts)){
		foreach($listopts as $k=>$v){
			$opts[$k]=$v;
		}
	}
	$sumfields=array();
	foreach($recs[0] as $k=>$v){
		if(preg_match('/\_(count|size)$/i',$k)){
			$opts["{$k}_class"]='align-right';
			$sumfields[]=$k;
		}
	}
	if(count($sumfields)){
		$opts['-sumfields']=implode(',',$sumfields);
	}
	if(isset($db['dbtype'])){
		switch(strtolower($db['dbtype'])){
			case 'postgres':
				if(isset($_SESSION['sql_last']) && stringContains($_SESSION['sql_last'],'pg_stat_activity')){
					foreach($recs as $i=>$rec){
						if(!isset($rec['pid'])){continue;}
						$recs[$i]['pid']='<div style="display:flex;"><a href="#" data-query="SELECT pg_cancel_backend('.$rec['pid'].')" data-div="nulldiv" data-nav="/php/admin.php" data-_menu="sqlprompt" data-func="toast_query" data-db="'.$db['name'].'" data-confirm="Kill this query?" onclick="return wacss.nav(this);"><span class="icon-erase w_danger w_small" style="margin-right:5px;"></span></a><div>'.$rec['pid'].'</div></div>';
					}
				}
			break;
			case 'mysql':
			case 'mysqli':
				if(isset($_SESSION['sql_last']) && stringContains($_SESSION['sql_last'],'processlist')){
					foreach($recs as $i=>$rec){
						if(!isset($rec['id'])){continue;}
						$recs[$i]['id']='<div style="display:flex;"><a href="#" data-query="KILL '.$rec['id'].'" data-div="nulldiv" data-nav="/php/admin.php" data-_menu="sqlprompt" data-func="toast_query" data-db="'.$db['name'].'" data-confirm="Kill this query?" onclick="return wacss.nav(this);"><span class="icon-erase w_danger w_small" style="margin-right:5px;"></span></a><div>'.$rec['id'].'</div></div>';
					}
				}
			break;
			case 'hana':
				if(isset($_SESSION['sql_last']) && stringContains($_SESSION['sql_last'],'m_connections')){
					foreach($recs as $i=>$rec){
						if(!isset($rec['connection_id'])){continue;}
						$recs[$i]['connection_id']='<div style="display:flex;"><a href="#" data-query="ALTER SYSTEM CANCEL SESSION \''.$rec['connection_id'].'\'" data-div="nulldiv" data-nav="/php/admin.php" data-_menu="sqlprompt" data-func="toast_query" data-db="'.$db['name'].'" data-confirm="Kill this query?" onclick="return wacss.nav(this);"><span class="icon-erase w_danger w_small" style="margin-right:5px;"></span></a><div>'.$rec['connection_id'].'</div></div>';
					}
				}
			break;
			case 'oracle':
				if(isset($_SESSION['sql_last']) && stringContains($_SESSION['sql_last'],'v$session')){
					foreach($recs as $i=>$rec){
						if(!isset($rec['sid'])){continue;}
						$recs[$i]['sid']='<div style="display:flex;"><a href="#" data-query="ALTER SYSTEM KILL SESSION \''.$rec['sid'].'\'" data-div="nulldiv" data-nav="/php/admin.php" data-_menu="sqlprompt" data-func="toast_query" data-db="'.$db['name'].'" data-confirm="Kill this query?" onclick="return wacss.nav(this);"><span class="icon-erase w_danger w_small" style="margin-right:5px;"></span></a><div>'.$rec['sid'].'</div></div>';
					}
				}
			break;
			case 'snowflake':
				if(isset($_SESSION['sql_last']) && stringContains($_SESSION['sql_last'],'query_history')){
					foreach($recs as $i=>$rec){
						if(!isset($rec['query_id'])){continue;}
						$recs[$i]['query_id']='<div style="display:flex;"><a href="#" data-query="SELECT SYSTEM$CANCEL_QUERY(\''.$rec['query_id'].'\')" data-div="nulldiv" data-nav="/php/admin.php" data-_menu="sqlprompt" data-func="toast_query" data-db="'.$db['name'].'" data-confirm="Kill this query?" onclick="return wacss.nav(this);"><span class="icon-erase w_danger w_small" style="margin-right:5px;"></span></a><div>'.$rec['query_id'].'</div></div>';
					}
				}
			break;
		}
	}
	$opts['-list']=$recs;
	return databaseListRecords($opts);
}
function sqlpromptListFields($recs){
	if(!is_array($recs) || !count($recs)){
		return translateText('No fields defined','',1);
	}
	$opts=array(
		'-list'=>$recs,
		'-hidesearch'=>1,
		'-tableclass'=>'wacss_table striped condensed responsive',
		'-listfields'=>'_dbfield,_dbtype_ex',
		'-thclass'=>'w_smallest',
		'-tdclass'=>'w_smallest',
		'_dbfield_options'=>array(
			'displayname'=>'Field',
			'style'=>'max-width:100px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;',
			'title'=>'%_dbfield%'
		),
		'_dbtype_ex_displayname'=>'Type'
	);
	return databaseListRecords($opts);
}
function sqlpromptListIndexes($recs){
	if(!is_array($recs)){
		if(strlen($recs)){return $recs;}
		return translateText('No indexes defined','',1);
	}
	if(!count($recs)){
		return translateText('No indexes defined','',1);
	}
	$opts=array(
		'-list'=>$recs,
		'-hidesearch'=>1,
		'-tableclass'=>'wacss_table striped condensed responsive',
		'-listfields'=>'key_name,column_name,is_primary,is_unique,seq_in_index',
		'-thclass'=>'w_smallest',
		'-tdclass'=>'w_smallest',
		'is_primary_displayname'=>'Pk',
		'is_primary_checkmark'=>1,
		'key_name_options'=>array(
			'displayname'=>'Index',
			'style'=>'max-width:100px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;',
			'title'=>'%key_name%'
		),
		'is_unique_displayname'=>'Un',
		'is_unique_checkmark'=>1,
		'column_name_displayname'=>'Column',
		'seq_in_index_displayname'=>'Seq',
		'index_type_displayname'=>'Type'
	);
	return databaseListRecords($opts);
}
function sqlpromptBuildQuery($db,$name,$str=''){
	global $DATABASE;
	//echo printValue($DATABASE[$db]);exit;
	switch(strtolower($DATABASE[$db]['dbtype'])){
		case 'memgraph':
			loadExtras('databases/memgraph');
			global $dbh_memgraph;
			$dbh_memgraph='';
			return trim(memgraphNamedQuery($name,$str));
		break;
		case 'mssql':
			loadExtras('mssql');
			global $dbh_mssql;
			$dbh_mssql='';
			return trim(mssqlNamedQuery($name,$str));
		break;
		case 'postgresql':
		case 'postgres':
		case 'postgre':
			loadExtras('postgresql');
			global $dbh_postgresql;
			$dbh_postgresql='';
			return trim(postgresqlNamedQuery($name,$str));
		break;
		case 'oracle':
			loadExtras('oracle');
			global $dbh_oracle;
			$dbh_oracle='';
			return trim(oracleNamedQuery($name,$str));
		break;
		case 'hana':
			loadExtras('hana');
			global $dbh_hana;
			$dbh_hana='';
			return trim(hanaNamedQuery($name,$str));
		break;
		case 'sqlite':
			loadExtras('sqlite');
			global $dbh_sqlite;
			$dbh_sqlite='';
			return trim(sqliteNamedQuery($name,$str));
		break;
		case 'duckdb':
			loadExtras('duckdb');
			return trim(duckdbNamedQuery($name,$str));
		break;
		case 'snowflake':
			loadExtras('snowflake');
			global $dbh_snowflake;
			$dbh_snowflake='';
			return trim(snowflakeNamedQuery($name,$str));
		break;
		case 'firebird':
			loadExtras('firebird');
			global $dbh_firebird;
			$dbh_firebird='';
			return trim(firebirdNamedQuery($name,$str));
		break;
		case 'ctree':
			loadExtras('ctree');
			global $dbh_ctree;
			$dbh_ctree='';
			return trim(ctreeNamedQuery($name,$str));
		break;
		case 'elastic':
			loadExtras('elastic');
			return trim(elasticNamedQuery($name,$str));
		break;
		case 'msaccess':
			loadExtras('msaccess');
			global $dbh_msaccess;
			$dbh_msaccess='';
			return trim(msaccessNamedQuery($name,$str));
		break;
		default:
			loadExtras('mysql');
			global $dbh_mysql;
			$dbh_mysql='';
			return trim(mysqlNamedQuery($name,$str));
		break;
	}
}
function sqlpromptNamedQueries(){
	global $DATABASE;
	$db=$_REQUEST['db'];
	$recs=array();
	switch(strtolower($DATABASE[$db]['dbtype'])){
		case 'memgraph':
			loadExtras('databases/memgraph');
			global $dbh_memgraph;
			$dbh_memgraph='';
			$recs=memgraphNamedQueryList();
		break;
		case 'mssql':
			loadExtras('mssql');
			global $dbh_mssql;
			$dbh_mssql='';
			$recs=mssqlNamedQueryList();
		break;
		case 'postgresql':
		case 'postgres':
		case 'postgre':
			loadExtras('postgresql');
			global $dbh_postgresql;
			$dbh_postgresql='';
			$recs=postgresqlNamedQueryList();
		break;
		case 'oracle':
			loadExtras('oracle');
			global $dbh_oracle;
			$dbh_oracle='';
			$recs=oracleNamedQueryList();
		break;
		case 'hana':
			loadExtras('hana');
			global $dbh_hana;
			$dbh_hana='';
			$recs=hanaNamedQueryList();
		break;
		case 'sqlite':
			loadExtras('sqlite');
			global $dbh_sqlite;
			$dbh_sqlite='';
			$recs=sqliteNamedQueryList();
		break;
		case 'duckdb':
			loadExtras('duckdb');
			$recs=duckdbNamedQueryList();
		break;
		case 'gigya':
			loadExtras('gigya');
			$recs=gigyaNamedQueryList();
		break;
		case 'splunk':
			loadExtras('splunk');
			$recs=splunkNamedQueryList();
		break;
		case 'ccv2':
			loadExtras('ccv2');
			$recs=ccv2NamedQueryList();
		break;
		case 'elastic':
			loadExtras('elastic');
			$recs=elasticNamedQueryList();
		break;
		case 'snowflake':
			loadExtras('snowflake');
			global $dbh_snowflake;
			$dbh_snowflake='';
			$recs=snowflakeNamedQueryList();
		break;
		case 'firebird':
			loadExtras('firebird');
			global $dbh_firebird;
			$dbh_firebird='';
			$recs=firebirdNamedQueryList();
		break;
		case 'ctree':
			loadExtras('ctree');
			global $dbh_ctree;
			$dbh_ctree='';
			$recs=ctreeNamedQueryList();
		break;
		case 'msaccess':
			loadExtras('msaccess');
			global $dbh_msaccess;
			$dbh_msaccess='';
			$recs=msaccessNamedQueryList();
		break;
		case 'mscsv':
			loadExtras('mscsv');
			global $dbh_mscsv;
			$dbh_mscsv='';
			$recs=mscsvNamedQueryList();
		break;
		case 'msexcel':
			loadExtras('msexcel');
			global $dbh_msexcel;
			$dbh_msexcel='';
			$recs=msexcelNamedQueryList();
		break;
		default:
			loadExtras('mysql');
			global $dbh_mysql;
			$dbh_mysql='';
			$recs=mysqlNamedQueryList();
		break;
	}
	return $recs;
}
function sqlpromptMonitorTools(){
	$recs=sqlpromptNamedQueries();

	if(!count($recs)){return '';}
	return databaseListRecords(array(
		'-list'=>$recs,
		'-hidesearch'=>1,
		'-listview'=>getView('sqlprompt_named_query'),
		'-pretable'=>'<div class="w_bold w_big" style="border-top:2px solid #f1f1f1;padding-top:10px;">Admin Tools</div><ul style="margin-top:0px;" class="nav-list '.configValue('admin_color').'"  >',
		'-posttable'=>'</ul>'
	));
}
function sqlpromptBuildTop5Ctree($db,$table){
	$fields=dbGetTableFields($db['name'],$table);
	if(!is_array($fields) || !count($fields)){
		return "select top 5 * from admin.{$table}";
	}
	$lines=[];
	foreach($fields as $field=>$info){
		if($info['_dbtype']=='tinyint'){
			$lines[]="\tcast({$field} as int) as {$field}";
		}
		elseif($info['_dbtype']=='character' && $info['_dblength'] > 255){
			$lines[]="\ttrim({$field}) as {$field}";
		}
		else{
			$lines[]="\t{$field}";
		}
	}
	$sql="SELECT TOP 5".PHP_EOL;
	$sql.=implode(','.PHP_EOL,$lines).PHP_EOL;
	$sql.="FROM admin.{$table}";
	return $sql;
}
//---------- begin function sqlpromptNormalizeColumnName ----------
/**
* @describe normalizes column names to lowercase with underscores
* @param $name string - column name
* @return string - normalized column name
* @usage $normalized=sqlpromptNormalizeColumnName('First Name');
*/
function sqlpromptNormalizeColumnName($name){
	// Convert to lowercase
	$name=strtolower($name);
	// Replace spaces with underscores
	$name=str_replace(' ','_',$name);
	// Replace other special characters with underscores
	$name=preg_replace('/[^a-z0-9_]/','_',$name);
	// Remove consecutive underscores
	$name=preg_replace('/_+/','_',$name);
	// Remove leading/trailing underscores
	$name=trim($name,'_');
	return $name;
}
?>
