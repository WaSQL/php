<?php
/*
	reqguard.php - decides what a web request is allowed to do.

	The request cannot be trusted to say whether it needs a login (_auth_required is only a hint a
	form may add), so these rules run on the server no matter what was posted:

	- not signed in: may only ADD to application tables and _forms, or submit a _forms form
	- signed in, not an admin: application tables, plus their own _users and _wpass records
	- admin: everything

	config.xml settings for sites that really need more:
		anonymous_edit_tables="survey,poll"		application tables visitors may EDIT without signing in
		anonymous_user_registration="1"			visitors may ADD to _users (never as an admin)
*/
//---------- begin function reqUserId ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe the _id of the signed in user, or 0
*/
function reqUserId(){
	global $USER;
	return isset($USER['_id']) && isNum($USER['_id'])?(int)$USER['_id']:0;
}
//---------- begin function reqRefuse ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe record why a request was refused. Always returns false.
*/
function reqRefuse($action,$reason){
	$table=isset($_REQUEST['_table']) && is_string($_REQUEST['_table'])?preg_replace('/[^a-z0-9_\.]+/i','?',$_REQUEST['_table']):'';
	$msg="WaSQL refused _action={$action}".(strlen($table)?" on {$table}":'').": {$reason}";
	$_REQUEST['process_error']=$msg;
	debugValue($msg);
	error_log($msg);
	//postedit reads XML: tell it plainly so it does not report success
	if($action=='POSTEDIT'){
		echo "<fatal_error>Fatal Error: {$msg}</fatal_error>";
		exit;
	}
	return false;
}
//---------- begin function reqIsSystemTable ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe true for WaSQL's own tables (leading underscore), with or without a schema prefix
*/
function reqIsSystemTable($table){
	foreach(explode('.',(string)$table) as $part){
		if(strlen($part) && $part[0]=='_'){return true;}
	}
	return false;
}
//---------- begin function reqConfigTables ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function reqConfigTables($key){
	global $CONFIG;
	if(!isset($CONFIG[$key])){return array();}
	return preg_split('/[\,\;\s]+/',strtolower(trim($CONFIG[$key])),-1,PREG_SPLIT_NO_EMPTY);
}
//---------- begin function reqOwnsRecord ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe true when a non-admin may change this system record: their own _users record,
*	or a _wpass or _forms record they created
*/
function reqOwnsRecord($table,$id){
	$uid=reqUserId();
	if(!$uid || !preg_match('/^[0-9]+$/',(string)$id)){return false;}
	if($table=='_users'){return (int)$id==$uid;}
	if($table=='_wpass' || $table=='_forms'){
		$rec=getDBRecord(array('-table'=>$table,'_id'=>(int)$id,'-nocache'=>1,'-fields'=>'_id,_cuser'));
		return isset($rec['_cuser']) && (int)$rec['_cuser']==$uid;
	}
	return false;
}
//---------- begin function reqProtectedUserFields ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe _users fields only an admin may set
*/
function reqProtectedUserFields(){
	return array('utype','active','apikey','guid');
}
//---------- begin function reqActionAllowed ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe called by processActions before it does anything. May remove request values the
*	user is not allowed to set.
*/
function reqActionAllowed($action){
	$writes=array('ADD','EDIT','POSTEDIT','DELETE','MULTI_UPDATE');
	$uid=reqUserId();
	$admin=isAdmin();
	if(in_array($action,$writes)){
		if(!reqCleanFieldNames($action)){return false;}
		$table=isset($_REQUEST['_table'])?$_REQUEST['_table']:'';
		if(!is_string($table)){return reqRefuse($action,'invalid table');}
		if(isset($_REQUEST['_id']) && !is_array($_REQUEST['_id']) && strlen($_REQUEST['_id']) && !preg_match('/^[0-9]+$/',$_REQUEST['_id'])){
			return reqRefuse($action,'invalid _id');
		}
		if($admin || !strlen($table)){return true;}
		if(!preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)?$/i',$table)){return reqRefuse($action,'invalid table name');}
		$table=strtolower($table);
		if(!$uid){
			unset($_REQUEST['_upsert']);
			if($action=='ADD'){
				if(!reqIsSystemTable($table) || $table=='_forms'){return true;}
				global $CONFIG;
				if($table=='_users' && !empty($CONFIG['anonymous_user_registration'])){
					reqStripUserFields();
					//say it outright: not every database gives the column a default
					$_REQUEST['utype']=1;
					return true;
				}
				return reqRefuse($action,'sign in required');
			}
			if($action!='DELETE' && !reqIsSystemTable($table) && in_array($table,reqConfigTables('anonymous_edit_tables'))){return true;}
			return reqRefuse($action,'sign in required');
		}
		if(!reqIsSystemTable($table)){return true;}
		unset($_REQUEST['_upsert'],$_REQUEST['_collection_field']);
		if($table=='_wpass' && $action=='ADD'){return true;}
		if($table=='_forms' && $action=='ADD'){return true;}
		if($action!='ADD' && $action!='MULTI_UPDATE' && reqOwnsRecord($table,isset($_REQUEST['_id'])?$_REQUEST['_id']:'')){
			if($table=='_users'){
				if($action=='DELETE'){return reqRefuse($action,'only an admin may delete users');}
				reqStripUserFields();
			}
			return true;
		}
		return reqRefuse($action,'only an admin may change this');
	}
	switch($action){
		case 'CRONPANEL':
		case 'CRONLIST':
			return $admin?true:reqRefuse($action,'admin only');
		case 'SESSION':
			return $uid?true:reqRefuse($action,'sign in required');
		case 'SETTINGS':
			if(!$uid){return reqRefuse($action,'sign in required');}
			if(isset($_REQUEST['_setfield']) && !(is_string($_REQUEST['_setfield']) && preg_match('/^[a-z0-9_\-\.]*$/i',$_REQUEST['_setfield']))){
				return reqRefuse($action,'invalid setting name');
			}
			if(!$admin && isset($_REQUEST['_userid']) && $_REQUEST['_userid']!=$uid){
				return reqRefuse($action,"only an admin may change another user's settings");
			}
			foreach(array_keys($_REQUEST) as $key){
				if(!preg_match('/^set\_(.+)$/',$key,$m)){continue;}
				if(!preg_match('/^[a-z0-9_\-\.]+$/i',$m[1]) || (!$admin && preg_match('/^global\_/i',$m[1]))){unset($_REQUEST[$key]);}
			}
			return true;
		case 'FORMS':
			//anyone may submit a form; only the person who made a submission may replace it
			if(!$admin && isset($_REQUEST['_forms_id']) && !reqOwnsRecord('_forms',$_REQUEST['_forms_id'])){
				unset($_REQUEST['_forms_id']);
			}
			return true;
		case 'EDITFIELD':
		case 'EDITFORM':
			if(!$uid){return reqRefuse($action,'sign in required');}
			if($action=='EDITFIELD'){
				$table=isset($_REQUEST['table'])?$_REQUEST['table']:'';
				$id=isset($_REQUEST['id'])?$_REQUEST['id']:'';
				$field=isset($_REQUEST['field'])?$_REQUEST['field']:'';
				if(!is_string($field) || !preg_match('/^[a-z0-9_>]+$/i',$field) || !preg_match('/^[0-9]+$/',(string)$id)){
					return reqRefuse($action,'invalid field or id');
				}
			}
			else{
				$table=isset($_REQUEST['-table'])?$_REQUEST['-table']:(isset($_REQUEST['_table'])?$_REQUEST['_table']:'');
				$id=isset($_REQUEST['_id'])?$_REQUEST['_id']:'';
				$field='';
				if(isset($_REQUEST['-table'],$_REQUEST['_table']) && $_REQUEST['-table']!==$_REQUEST['_table']){
					return reqRefuse($action,'two different tables');
				}
			}
			if(!is_string($table) || !preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)?$/i',$table)){return reqRefuse($action,'invalid table name');}
			if($admin){return true;}
			//request values here become form options, some of which run queries
			foreach(array_keys($_REQUEST) as $key){
				if(preg_match('/(\_tvals|\_dvals|\_eval|\_query|\-query|\-eval|\-where)$/i',$key)){unset($_REQUEST[$key]);}
			}
			$table=strtolower($table);
			if(!reqIsSystemTable($table)){return true;}
			if(!reqOwnsRecord($table,$id)){return reqRefuse($action,'only an admin may view this');}
			if($table=='_users' && in_array(strtolower($field),reqProtectedUserFields())){return reqRefuse($action,'admin only field');}
			return true;
	}
	return true;
}
//---------- begin function reqCleanFieldNames ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe field names from the request become array keys of database options and, for json
*	fields, part of evaluated code: drop any that could be an option (-where, -table) or hold a quote
*/
function reqCleanFieldNames($action){
	$valid='/^[^\-\'"\\\\\$\s][^\'"\\\\\$]*$/';
	foreach(array('_fields','_formfields') as $key){
		if(!isset($_REQUEST[$key])){continue;}
		if(!is_string($_REQUEST[$key])){return reqRefuse($action,"invalid {$key}");}
		$keep=array();
		foreach(explode(',',str_replace(' ','',$_REQUEST[$key])) as $field){
			if(preg_match($valid,$field)){$keep[]=$field;}
		}
		$_REQUEST[$key]=implode(',',$keep);
	}
	//json fields arrive as field>attr>attr2 and ADD reads those names straight from the request (bug #113)
	foreach(array_keys($_REQUEST) as $key){
		if(strpos((string)$key,'>')!==false && !preg_match($valid,(string)$key)){unset($_REQUEST[$key]);}
	}
	if($action=='MULTI_UPDATE'){
		foreach(array_keys($_REQUEST) as $key){
			if(preg_match('/^(.+)\_([0-9]+)\_prev$/s',$key,$m) && !preg_match('/^[a-z0-9_]+$/i',$m[1])){unset($_REQUEST[$key]);}
		}
	}
	return true;
}
//---------- begin function reqHasSqlTag ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe true when anything the visitor sent contains an <sql> tag, whole or in part, plain or encoded.
*	addDBRecord and editDBRecord then treat such tags as text. Looks at the request as it arrived and as it is now,
*	because page code may have decoded parts of it.
*/
function reqHasSqlTag(){
	static $arrived=null;
	if($arrived===null){
		$raw=function_exists('getallheaders')?array_values((array)getallheaders()):array();
		$raw[]=isset($_SERVER['REQUEST_URI'])?$_SERVER['REQUEST_URI']:'';
		if(PHP_SAPI!='cli'){$raw[]=(string)@file_get_contents('php://input',false,null,0,8388608);}
		$arrived=reqFindSqlTag(array($raw,$_GET,$_POST,$_COOKIE,$_FILES));
	}
	return $arrived || reqFindSqlTag($_REQUEST);
}
//---------- begin function reqFindSqlTag ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function reqFindSqlTag($val,$depth=0){
	if(is_array($val)){
		foreach($val as $k=>$v){
			if(reqFindSqlTag((string)$k,$depth) || reqFindSqlTag($v,$depth)){return true;}
		}
		return false;
	}
	if(!is_string($val) || strlen($val) < 4){return false;}
	if(stripos($val,'<sql')!==false || stripos($val,'</sql')!==false){return true;}
	if($depth > 3){return false;}
	$tries=array();
	if(strpos($val,'%')!==false){$tries[]=rawurldecode($val);}
	if(strpos($val,'&')!==false){$tries[]=html_entity_decode($val,ENT_QUOTES|ENT_HTML5,'UTF-8');}
	if(stripos($val,'\\u003c')!==false){$tries[]=str_ireplace('\\u003c','<',$val);}
	if(strpos($val,'\\')!==false){$tries[]=stripslashes($val);}
	if(strlen($val)%4==0 && preg_match('/^[a-z0-9\+\/]+\=*$/i',$val)){$tries[]=(string)base64_decode($val,true);}
	foreach($tries as $try){
		if($try!==$val && reqFindSqlTag($try,$depth+1)){return true;}
	}
	return false;
}
//---------- begin function reqStripUserFields ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe remove admin only _users fields. Stripped rather than refused because the standard
*	profile form submits utype and active along with everything else.
*/
function reqStripUserFields(){
	$protected=reqProtectedUserFields();
	if(!isset($_REQUEST['_fields']) && isset($_REQUEST['_formfields'])){$_REQUEST['_fields']=$_REQUEST['_formfields'];}
	foreach(array('_fields','_formfields') as $key){
		if(!isset($_REQUEST[$key])){continue;}
		$keep=array();
		foreach(explode(',',$_REQUEST[$key]) as $field){
			$base=strtolower(preg_replace('/[\>\[].*$/s','',$field));
			if(strlen($base) && $base[0]!='_' && !in_array($base,$protected)){$keep[]=$field;}
		}
		$_REQUEST[$key]=implode(',',$keep);
	}
	foreach(array_keys($_REQUEST) as $key){
		$base=strtolower(preg_replace('/[\>\[].*$/s','',$key));
		if(in_array(preg_replace('/\_base64$/','',$base),$protected)){unset($_REQUEST[$key]);}
	}
}
//---------- begin function reqSessionKeyAllowed ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe may _action=SESSION set this key? Never the ones that sign people in or name files.
*/
function reqSessionKeyAllowed($key,$val){
	if(is_array($val)){return false;}
	$key=strtolower((string)$key);
	if(!strlen($key) || $key[0]=='_'){return false;}
	return !in_array($key,array('okta','authcode','authkey','wasqlguid','w_minify','phpsessid','guid'));
}
//---------- begin function reqUnusedName ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe a file name next to $afile that is not taken yet
*/
function reqUnusedName($afile){
	$parts=pathinfo($afile);
	$ext=isset($parts['extension'])?'.'.$parts['extension']:'';
	do{
		$new=$parts['dirname'].'/'.$parts['filename'].'_'.bin2hex(random_bytes(4)).$ext;
	}while(is_file($new));
	return $new;
}
//---------- begin function commonUploadActiveName ----
/**
* @describe true for files a browser runs as part of your site (html, svg, js...). Visitors who are
*	not signed in may not upload them. $CONFIG['upload_allow_extensions'] can allow one again.
* @param name string - file name
* @return boolean
*/
function commonUploadActiveName($name){
	global $CONFIG;
	$bad=array('htm','html','xhtml','xht','shtml','svg','svgz','js','mjs','xml','xsl','swf');
	if(isset($CONFIG['upload_allow_extensions'])){
		$bad=array_diff($bad,preg_split('/[\,\;\s]+/',strtolower(trim($CONFIG['upload_allow_extensions']))));
	}
	$parts=explode('.',strtolower(trim((string)$name)));
	array_shift($parts);
	return count(array_intersect($parts,$bad)) > 0;
}
//---------- begin function reqSign ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe sign a value the server sends to the browser and expects back unchanged
*/
function reqSign($str){
	$secret=userTokenSecret();
	if(!strlen($secret)){return '';}
	return $str.'.'.userTokenEncode(hash_hmac('sha256','req|'.userTokenAudience().'|'.$str,$secret,true));
}
//---------- begin function reqVerify ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe the original value of a reqSign string, or null when it was not signed by this server
*/
function reqVerify($signed){
	if(!is_string($signed)){return null;}
	$pos=strrpos($signed,'.');
	if($pos===false){return null;}
	$str=substr($signed,0,$pos);
	$expect=reqSign($str);
	return strlen($expect) && hash_equals($expect,$signed)?$str:null;
}
//---------- begin function reqPushFileAllowed ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe may _pushfile send this file? Admins: anything under the site or WaSQL folders.
*	Everyone else: the temp folder, and ordinary files under the site folder.
*/
function reqPushFileAllowed($afile,$destroy=false){
	$real=realpath((string)$afile);
	if($real===false || !is_file($real)){return false;}
	$real=str_replace('\\','/',$real);
	$inside=function($dir) use ($real){
		$dir=realpath((string)$dir);
		if($dir===false){return false;}
		return stripos($real,rtrim(str_replace('\\','/',$dir),'/').'/')===0;
	};
	$temp=$inside(getWasqlTempPath());
	if(isAdmin()){return $temp || $inside($_SERVER['DOCUMENT_ROOT']) || $inside(getWasqlPath());}
	//only temporary export files may be deleted after sending
	if($destroy && !$temp){return false;}
	if($temp){return true;}
	if(!$inside($_SERVER['DOCUMENT_ROOT'])){return false;}
	$root=str_replace('\\','/',realpath($_SERVER['DOCUMENT_ROOT']));
	$rel=strtolower(substr($real,strlen($root)));
	//no hidden files or folders, scripts, settings, databases, logs or keys
	if(strpos($rel,'/.')!==false){return false;}
	if(commonUploadDangerousName(basename($rel))){return false;}
	if(preg_match('/(\.(ini|conf|cfg|db|db3|sqlite|sqlite3|log|sql|bak|key|pem|pfx|env|yml|yaml|sh|ps1|bat)|\/(config|postedit|sync)\.xml|\_token\.txt)$/',$rel)){return false;}
	return true;
}
?>
