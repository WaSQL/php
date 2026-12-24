<?php
/*
	aisql.php - read-only SQL over HTTPS for AI tools. wamcp on another WaSQL server calls it.
		POST JSON: {"aikey":"...","db":"name","sql":"select ...","timeout":120}
		Answer:    {"ok":1,"rows":[...]} or {"ok":0,"error":"..."}
	The aikey is shown on the DaSQL page of the backend. It works only here and in wamcp. See php/extras/aisql.php.
*/
$progpath=dirname(__FILE__);
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
ini_set('display_errors',0);
ini_set('log_errors',1);
ini_set('error_log',dirname($progpath).'/logs/wasql_errors.log');
date_default_timezone_set('America/Denver');
ob_start();
$aisql_post=json_decode((string)file_get_contents('php://input',false,null,0,1048576),true);
//only the body counts: no login of any other kind may take part
$_REQUEST=$_GET=$_POST=$_COOKIE=array();
foreach(array_keys($_SERVER) as $aisql_name){
	if(preg_match('/^(REDIRECT_)?HTTP_(AUTHORIZATION|COOKIE|WASQL_)/i',$aisql_name)){unset($_SERVER[$aisql_name]);}
}
include_once("{$progpath}/common.php");
global $CONFIG;
global $DATABASE;
global $USER;
include_once("{$progpath}/config.php");
if(isset($CONFIG['timezone'])){@date_default_timezone_set($CONFIG['timezone']);}
include_once("{$progpath}/wasql.php");
include_once("{$progpath}/database.php");
include_once("{$progpath}/user.php");
loadExtras('aisql');
/**
* @describe writes the JSON answer and exits
* @param data array
* @return void
* @usage aisqlAnswer(array('ok'=>0,'error'=>'...'));
*/
function aisqlAnswer($data){
	while(ob_get_level()){ob_end_clean();}
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
}
if(!is_array($aisql_post)){aisqlAnswer(array('ok'=>0,'error'=>'POST a JSON body'));}
$USER=aisqlUser(isset($aisql_post['aikey'])?$aisql_post['aikey']:'');
if(!isset($USER['_id'])){aisqlAnswer(array('ok'=>0,'error'=>'The aikey is missing or not valid on this server. Get a new one from its DaSQL page.'));}
$aisql_db=isset($aisql_post['db'])?strtolower(trim((string)$aisql_post['db'])):'';
if(!strlen($aisql_db)){$aisql_db=$CONFIG['database'];}
$aisql_info=isset($DATABASE[$aisql_db])?$DATABASE[$aisql_db]:array();
$aisql_ok=isset($aisql_info['dbtype']) && !(isset($aisql_info['wamcp']) && strtolower($aisql_info['wamcp'])=='false');
if($aisql_ok && isset($aisql_info['access']) && strtolower($aisql_info['access'])!='all'){
	$aisql_ok=in_array(strtolower($USER['username']),array_map('trim',explode(',',strtolower($aisql_info['access']))));
}
if(!$aisql_ok){aisqlAnswer(array('ok'=>0,'error'=>"Database '{$aisql_db}' is not available"));}
$aisql_timeout=isset($aisql_post['timeout'])?min(600,max(1,(int)$aisql_post['timeout'])):120;
set_time_limit($aisql_timeout+30);
$aisql_run=aisqlRun($aisql_db,isset($aisql_post['sql'])?$aisql_post['sql']:'',$aisql_timeout);
aisqlAnswer(strlen($aisql_run['error'])?array('ok'=>0,'error'=>$aisql_run['error']):array('ok'=>1,'rows'=>$aisql_run['rows']));
?>
