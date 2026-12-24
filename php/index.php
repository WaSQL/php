<?php
$starttime=microtime(true);
$loadtimes=array();
//verify a few functions
if(!function_exists('simplexml_load_file')){
	echo "You will first need to install php-xml for WaSQL to work.";
	exit;
}
if(!function_exists('mb_internal_encoding')){
	echo "You will first need to install php-mbstring for WaSQL to work.";
	exit;
}
if(!function_exists('zip_open')){
	//echo "You will first need to install php-zip for WaSQL to work.";
	//exit;
}
if(!function_exists('curl_init')){
	echo "You will first need to install php-curl for WaSQL to work.";
	exit;
}
//Set upload size
//Set Post Max Size
ini_set('POST_MAX_SIZE', '128M');
ini_set('UPLOAD_MAX_FILESIZE', '120M');
ini_set('max_execution_time', 86400);
set_time_limit(86400);
$_SERVER['TIME_START']=microtime(true);
$progpath=dirname(__FILE__);
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', dirname($progpath) . '/logs/wasql_errors.log');
//set the default time zone
date_default_timezone_set('America/Denver');
//includes
$stime=microtime(true);
global $wasql_debugValueContent;
$wasql_debugValueContent='';
include_once("$progpath/common.php");
//make sure the temp folder it available
$temp_path=getWasqlTempPath();
if(!file_exists($temp_path)){
	buildDir($temp_path);
}
if(!file_exists($temp_path)){
	echo "Error: unable to create {$temp_path} directory.  You will need to create this folder.";exit;
}
//php/temp is served by the web server (Alias /php/), so it gets a .htaccess that blocks scripts and secrets.
//It is written HERE, from the tracked template php/temp.htaccess, never tracked in git: php/temp is a symlink on
//many boxes (e.g. -> /tempdata/wasql), and a git pull that writes a tracked file into it replaces the symlink with
//a root-owned folder - which broke every page on bd-dis-wasqld01 (fopen failed in commonIncludeFunctionCode).
//A filesize check keeps it cheap and picks up template changes.
$temp_htaccess_src="{$progpath}/temp.htaccess";
$temp_htaccess_dst="{$temp_path}/.htaccess";
if(is_file($temp_htaccess_src) && (!is_file($temp_htaccess_dst) || filesize($temp_htaccess_dst)!==filesize($temp_htaccess_src))){
	@copy($temp_htaccess_src,$temp_htaccess_dst);
}
//Rewrite and redirect SimpleSAMLphp requests here as an alternative to using a rewrite rule in the .htaccess file
$simplesaml_alias='simplesaml/';
$simplesaml_webroot='/php/extras/simplesamlphp/www/';
if(isset($_REQUEST['_view']) && ($pos=strpos($_REQUEST['_view'],$simplesaml_alias))===0){
	$simplesamlphp_url=$simplesaml_webroot;
	$url=substr_replace($_REQUEST['_view'],$simplesamlphp_url,$pos,strlen($simplesaml_alias)); // Replace first occurrence of the alias only
	header('Location: '.$url);
	exit;
}
$loadtimes['common']=number_format((microtime(true)-$stime),3);
if(isset($_REQUEST['_view'])){
//check for minify redirect
	if(preg_match('/^w_min\/minify\_(.*?)\.css$/i',$_REQUEST['_view'],$m)){
		$wpath=getWasqlPath('php');
		$file="{$wpath}/minify_css.php";
		$_REQUEST['_minify_']=$m[1];
		$ok=include_once($file);
		//header("Location: /php/minify_css.php?_minify_={$m[1]}",TRUE,301);
		exit;
	}
	if(preg_match('/^w_min\/minify\_(.*?)\.js$/i',$_REQUEST['_view'],$m)){
		$wpath=getWasqlPath('php');
		$file="{$wpath}/minify_js.php";
		$_REQUEST['_minify_']=$m[1];
		$ok=include_once($file);
		//header("Location: /php/minify_js.php?_minify_={$m[1]}",TRUE,301);
		exit;
	}
	//check for special user login path
	$url_parts=preg_split('/\/+/',preg_replace('/^\/+/','',$_REQUEST['_view']));
	if($url_parts[0]=='u'){
		//u=user   /u/username/apikey/pagename/....
		array_shift($url_parts);
		$_REQUEST['username']=array_shift($url_parts);
		$_REQUEST['apikey']=array_shift($url_parts);
		$_REQUEST['_auth']=1;
		$_REQUEST['_view']=implode('/',$url_parts);
	}
	elseif($url_parts[0]=='t'){
		//t= template  /t/4/forms/....
		array_shift($url_parts);
		$_REQUEST['_template']=array_shift($url_parts);
		$_REQUEST['_view']=implode('/',$url_parts);
	}
}
else{$url_parts=array();}
global $CONFIG;

$stime=microtime(true);
include_once("{$progpath}/config.php");
//hide tech fingerprint unless show_server is 1/true (Server header is controlled by Apache ServerTokens)
if(!isset($CONFIG['show_server']) || !in_array(strtolower(trim($CONFIG['show_server'])),array('1','true'))){
	@header_remove('X-Powered-By');
}
//check for timezone
if(isset($CONFIG['timezone'])){
	@date_default_timezone_set($CONFIG['timezone']);
}
else{
	@date_default_timezone_set('America/Denver');
}
if(isset($CONFIG['max_execution_time'])){
	ini_set('max_execution_time', $CONFIG['max_execution_time']);
	set_time_limit($CONFIG['max_execution_time']);
}
$loadtimes['config']=number_format((microtime(true)-$stime),3);
$stime=microtime(true);
include_once("$progpath/wasql.php");
$loadtimes['wasql']=number_format((microtime(true)-$stime),3);
$stime=microtime(true);
include_once("$progpath/database.php");
$loadtimes['database']=number_format((microtime(true)-$stime),3);
//launch setup on new databases;
if(!isDBTable('_users')){
	if(is_file("{$progpath}/admin/setup_functions.php")){
    	include_once("{$progpath}/admin/setup_functions.php");
	}
	$body=getFileContents("{$progpath}/admin/setup_body.htm");
	$controller=getFileContents("{$progpath}/admin/setup_controller.php");
	echo evalPHP(array($controller,$body));
	echo $wasql_debugValueContent;
	exit;
}
//check for tiny urls - /y/B49Z  - checks the _tiny table
if(count($url_parts)==2 && $url_parts[0]=='y'){
	include_once("$progpath/schema.php");
	loadExtras('tiny');
	$url=tinyCode($url_parts[1]);
	if(preg_match('/^http/i',$url)){
    	header("Location: {$url}");
    	exit;
	}
}
$stime=microtime(true);
include_once("$progpath/sessions.php");
$loadtimes['sessions']=number_format((microtime(true)-$stime),3);
$stime=microtime(true);
include_once("$progpath/user.php");
$loadtimes['user']=number_format((microtime(true)-$stime),3);
//IP firewall - turn away blocked / probing clients before any page work (logged-in users exempt, fail-open)
commonBlockedIpsCheck();
global $CONFIG;
if(isset($CONFIG['allow_origin']) && strlen($CONFIG['allow_origin'])){
	switch(strtolower($CONFIG['allow_origin'])){
		case '*':
		case 'all':
			$CONFIG['allow_origin']='*';
		break;
	}
	@header("Access-Control-Allow-Origin: {$CONFIG['allow_origin']}");
}
if(isset($CONFIG['allow_methods']) && strlen($CONFIG['allow_methods'])){
	@header("Access-Control-Allow-Methods: {$CONFIG['allow_methods']}");
}
if(isset($CONFIG['allow_headers']) && strlen($CONFIG['allow_headers'])){
	@header("Access-Control-Allow-Headers: {$CONFIG['allow_headers']}");
}
if(isset($CONFIG['allow_credentials'])){
	@header('Access-Control-Allow-Credentials:true');
}
if(!isset($CONFIG['allow_frames']) || !$CONFIG['allow_frames']){
	@header('X-Frame-Options: SAMEORIGIN');
}
else{
	//Allowing all domains is the default. Don't set the X-Frame-Options header at all if you want that.
	//@header('X-Frame-Options: ALLOWALL');
}
if(!isset($CONFIG['xss_protection']) || !$CONFIG['xss_protection']){
	@header('X-XSS-Protection: 1; mode=block');
}
//check for url_eval
if(isset($CONFIG['url_eval'])){
	$out=includePage($CONFIG['url_eval'],array());
}
//X-Content-Type-Options
@header('X-Content-Type-Options: nosniff');
//check for valid_hosts in CONFIG settings and reject if needed
if(isset($CONFIG['valid_hosts'])){
	$valid_hosts=preg_split('/[\s\,\;]+/',strtolower(trim($CONFIG['valid_hosts'])));
    if(count($valid_hosts)){
	    $valid=0;
	    $host=strtolower(trim($_SERVER['HTTP_HOST']));
	    if(!in_array($host,$valid_hosts)){
			$msg="Unauthorized host";
			$defmsg='';
			$exts=array('','_1','_2','_3','_4','_5','_6','_7','_8','_9');
			foreach($exts as $ext){
				$key='invalid_host_msg'.$ext;
				if(isset($CONFIG[$key])){
					$found=0;
					$pairs=preg_split('/\;+/',$CONFIG[$key]);
		            foreach($pairs as $pair){
		            	list($k,$v)=preg_split('/\=/',$pair,2);
		                if(!strlen($v) && !strlen($defmsg)){$defmsg=$k;}
						if(stringContains($host,$k)){
							$msg=$v;
							$found=1;
						}
						if($found==1){break;}
					}
				}
			}
			if(strlen($defmsg) && $msg=='Unauthorized host'){$msg=$defmsg;}
			header('HTTP/1.0 403 Forbidden');
			echo "{$msg}<br>\n";
			error_log("Unauthorized WaSQL host:{$host}, [{$_SERVER['REQUEST_URI']}] [{$msg}]",4);
		    exit;
		}
	}
}
//check for valid_uhosts in CONFIG settings and reject if needed
if(isset($CONFIG['valid_uhosts'])){
    $valid_hosts=preg_split('/[\s\,\;]+/',strtolower(trim($CONFIG['valid_uhosts'])));
    if(count($valid_hosts)){
	    $valid=0;
	    $host=strtolower(trim($_SERVER['UNIQUE_HOST']));
	    if(!in_array($host,$valid_hosts)){
			$msg="Unauthorized host";
			$defmsg='';
			$exts=array('','_1','_2','_3','_4','_5','_6','_7','_8','_9');
			foreach($exts as $ext){
				$key='invalid_host_msg'.$ext;
				if(isset($CONFIG[$key])){
					$found=0;
					$pairs=preg_split('/\;+/',$CONFIG[$key]);
	                foreach($pairs as $pair){
	                    list($k,$v)=preg_split('/\=/',$pair,2);
	                    if(!strlen($v) && !strlen($defmsg)){$defmsg=$k;}
						if(stringContains($host,$k)){
							$msg=$v;
							$found=1;
						}
						if($found==1){break;}
					}
				}
			}
			if(strlen($defmsg) && $msg=='Unauthorized host'){$msg=$defmsg;}
			header('HTTP/1.0 403 Forbidden');
			echo "{$msg}<br>\n";
			error_log("Unauthorized WaSQL uhost:{$host}, [{$_SERVER['REQUEST_URI']}] [{$msg}]",4);
	        exit;
		}
	}
}
//_locale_
if(isset($_REQUEST['_locale_'])){
	$_SESSION['REMOTE_LANG']=$_REQUEST['_locale_'];
}
//push file?
if(isset($_REQUEST['_pushfile'])){
	$params=array();
	if(isset($_REQUEST['-attach']) && $_REQUEST['-attach']==0){$params['-attach']=0;}
	if(isset($_REQUEST['-destroy']) && $_REQUEST['-destroy']==1){$params['-destroy']=1;}
	if(isset($_REQUEST['_filename'])){$params['-filename']=decodeBase64($_REQUEST['_filename']);}
	if(isset($_REQUEST['_ctype'])){$params['-ctype']=decodeBase64($_REQUEST['_ctype']);}
	$afile=decodeBase64($_REQUEST['_pushfile']);
	//for security purposes, only push files this user may have
	if(!reqPushFileAllowed($afile,!empty($params['-destroy']))){
		echo "Error: denied push request";
		exit;
	}
	//echo $afile.printValue($params)."DEBUG".printValue($_REQUEST);exit;
 	$ok=pushFile($afile,$params);
}
//_dblistrecords
if(isset($_REQUEST['_dblistrecords']) && $_REQUEST['_dblistrecords']==1 && isset($_REQUEST['_dblistrecords_params'])){
	//these options can hold any query, so only accept what this server signed
	$signed=reqVerify($_REQUEST['_dblistrecords_params']);
	if($signed===null){
		echo 'This list has expired. Please reload the page.';
		exit;
	}
	$params=json_decode(base64_decode($signed),true);
	$opts=$params['opts'];
	$db=$params['db'];
	$json=array(
		'db'=>$params['db'],
		'opts'=>$params['opts'],
		'id'=>$params['id']
	);
	$opts['_dblistrecords']=1;
	$opts['_dblistrecords_params']=reqSign(base64_encode(json_encode($json)));
	//echo $db.printValue($opts);exit;
	echo dbListRecords($db,$opts);
	exit;
}
//push export
if(isset($_REQUEST['_pushexport']) && $_REQUEST['_pushexport']==1 && isset($_REQUEST['_pushparams'])){
	//these options can name functions to call, so only accept what this server signed
	$signed=reqVerify($_REQUEST['_pushparams']);
	if($signed===null){
		echo 'This export has expired. Please reload the page.';
		exit;
	}
	$params=json_decode(base64_decode($signed),true);
	$params['-export_now']=1;
	//load the page to get extra functions
	if(isset($params['-page_name'])){
		$inc=loadPage($params['-page_name']);
	}
	//echo printValue($params);exit;
	//sleep(1);
	$afile=databaseListRecords($params);
	if(is_file($afile)){
		$bfile=base64_encode($afile);
		echo '<a href="/php/index.php?_pushfile='.$bfile.'" data-onload="this.click();" onclick="removeDiv(this);" style="text-decoration:none;padding-top:3px;" title="Download CSV Export" class="btn" ><span class="icon-download  w_warning w_bold w_blink"></span></a>';
	}
	else{
		echo '<a href="#" onclick="alert(this.title);removeDiv(this);return false;" style="text-decoration:none;padding-top:3px;" title="FAILED to Create CSV Export" class="btn" ><span class="icon-block w_danger w_bold"></span></a>';
	}
	exit;
}
//Fix up REQUEST
foreach($_REQUEST as $key=>$val){
	if(is_array($val)){continue;}
	//get rid of some dumb Request keys like __ktv -they are just google analytics stuff
	if(preg_match('/^\_\_[a-z]{2,4}$/',$key)){unset($_REQUEST[$key]);}
	//Dreamhost FIX - body field was getting stripped out in $_REQUEST, but not $_POST
 	if(isset($_REQUEST[$key]) && !strlen($_REQUEST[$key]) && isset($_POST[$key]) && strlen($_POST[$key])){
    	$_REQUEST[$key]=$_POST[$key];
	}
	//Check for inline image value
	if(isset($_REQUEST["{$key}_inline"]) && $_REQUEST["{$key}_inline"]==1){
        $ok=processInlineImage($val,$key);
	}
}
//Check for ping
$request_count=0;
foreach($_REQUEST as $k=>$v){
	if(stringBeginsWith($k,'_')){continue;}
	$request_count+=1;
}
if(isset($_REQUEST['ping']) && $request_count==1){
	$json=array(
		'status'=>'success',
		'time'=>number_format((microtime(true)-$starttime),3),
		'site'=>$_SERVER['HTTP_HOST'],
		'hostname'=>gethostname()
	);
	$json['days_since_activity']=getDBRecords(array(
		'-query'=>"select utype,timestampdiff(DAY,NOW(),max(_adate)) as days_since_activity from _users group by utype",
		'-index'=>'utype'
	));
	foreach($loadtimes as $k=>$v){
		$json[$k]=$v;
	}
	//if linux add loadavg
	if(!isWindows()){
		$out=cmdResults('cat /proc/loadavg');
		$json['loadavg']=$out['stdout'];
		$parts=preg_split('/\ +/',$json['loadavg']);
		$json['loadavg_1']=$parts[0];
		$json['loadavg_5']=$parts[1];
		$json['loadavg_15']=$parts[2];

		//contains two numbers: the uptime of the system (seconds), and the amount of time spent in idle process
		$out=cmdResults('cat /proc/uptime');
		list($uptime,$idle)=preg_split('/\ /',trim($out['stdout']));
		$json['uptime']=$uptime;
		$json['uptime_verbose']=verboseTime($json['uptime']);
	}
	else{
		//Get-CimInstance replaces wmic (removed from Windows 11 24H2+)
		loadExtras('system');
		$cimrows=systemWinCim('Win32_OperatingSystem',array("@{n='bootdate';e={\$_.LastBootUpTime.ToString('yyyy-MM-dd HH:mm:ss')}}"));
		$bootdate=isset($cimrows[0]['bootdate'])?$cimrows[0]['bootdate']:'';
		$json['bootdate']=$bootdate;
		$json['uptime']=strlen($bootdate)?time()-strtotime($bootdate):0;
		$json['uptime_verbose']=verboseTime($json['uptime']);
	}
	$json=json_encode($json);
	//header("Content-Type: application/json; charset=UTF-8");echo $json;exit;
	echo "WaSQL".base64_encode(encrypt($json,$_SERVER['HTTP_HOST']));
	//
	exit;
}

//Check for upload_progress
if(isset($_REQUEST['get_upload_progress_json']) && $_REQUEST['get_upload_progress_json']==1){
	$key = ini_get("session.upload_progress.prefix") . $_REQUEST[ini_get("session.upload_progress.name")];
	$msg="Key:{$key}<br>".PHP_EOL;
	$msg.=printValue($_REQUEST).PHP_EOL;
	if(isset($_SESSION[$key])){
		echo json_encode($_SESSION[$key], JSON_PRETTY_PRINT);
		echo buildOnLoad("setTimeout('formShowUploadProgress(\\'{$_REQUEST['name']}\\')',3000);");
	}
	else{
		echo "Upload Complete";
		//echo buildOnLoad("removeId('centerpop99');");
		echo buildOnLoad("setTimeout('formShowUploadProgress(\\'{$_REQUEST['name']}\\')',3000);");
	}
	$msg.=printValue($_SESSION).PHP_EOL.PHP_EOL;
	$wpath=dirname( dirname(__FILE__) );
	if(PHP_OS == 'WINNT' || PHP_OS == 'WIN32' || PHP_OS == 'Windows'){
		$logfile="{$wpath}\\logs\\upload.log";
		$logfile=str_replace("/","\\",$logfile);
	}
	else{
	   	$logfile="{$wpath}/logs/upload.log";
	}
	if(!is_file($logfile) || filesize($logfile) > 1000000 ){
        setFileContents($logfile,$msg);
    }
    else{
        appendFileContents($logfile,$msg);
    }
	exit;
}

//Check for send_phone_auth
if(isset($_REQUEST['send_phone_auth']) && $_REQUEST['send_phone_auth']==1 && isset($_REQUEST['phone']) && strlen($_REQUEST['phone'])){
	$ok=loadExtras('plivo');
	if(!isset($CONFIG['plivo_loaded'])){
		echo $ok;exit;
	}
	$urecs=getDBRecords(array('-table'=>'_users','phone'=>$_REQUEST['phone'],'-fields'=>'_id,phone,password'));
	if(!isset($urecs[0])){
		echo 'Account Not Found';
		exit;
	}
	elseif(isset($urecs[1])){
		echo 'Not Unique Error';
		echo printValue($urecs);
		exit;
	}
	$pw=mt_rand(100000, 999999);
	$ok=editDBRecordById('_users',$urecs[0]['_id'],array('password'=>userEncryptPW($pw)));
	$txt="Your Authorization Code is: {$pw}";
	$ok=plivoSendMsg($urecs[0]['phone'],$txt,true);
	echo "Sent";
	exit;
}
//Check for heartbeat
if(isset($_REQUEST['_heartbeat']) && $_REQUEST['_heartbeat']==1){
	echo '<heartbeat>' . time() . '</heartbeat>'."\n";
	$t=isNum($_REQUEST['t'])?$_REQUEST['t']:60;
	$div=isNum($_REQUEST['div'])?$_REQUEST['div']:'null';
	echo buildOnLoad("scheduleHeartbeat('{$div}',{$t});");
	exit;
}
//check for favicon request
if(!isset($_REQUEST['_view']) || strlen(trim($_REQUEST['_view']))==0){
	if(isset($_REQUEST['favicon.ico'])){
		$_REQUEST['_view']='favicon.ico';
	}
	elseif(isset($CONFIG['index'])){$_REQUEST['_view']=$CONFIG['index'];}
    else{$_REQUEST['_view']='index';}
}
elseif($_REQUEST['_view']=='index' && isset($CONFIG['index']) && $CONFIG['index'] != 'index'){
	$_REQUEST['_view']=$CONFIG['index'];
}
//Check for special cases:  admin, errors
switch(strtolower($_REQUEST['_view'])){
    case 'admin':
    case 'wp-admin':
    case 'a':
    	if(!isDBPage($_REQUEST['_view'])){
	    	header('Location: /php/admin.php');
	    	exit;
		}
    break;
}

if(isAjax()){
	if(isset($_REQUEST['_serverdate'])){
		$dateformat=isset($_REQUEST['_dateformat'])?$_REQUEST['_serverdate']:"F j, Y, g:i a";
		echo date($dateformat);
		exit;
    }
}
//get_magic_quotes_gpc fix if it is on
wasqlMagicQuotesFix();
global $CONFIG;
//check for maintenance_datetime.  start, stop, format
if(isset($CONFIG['maintenance']) && strlen($CONFIG['maintenance'])){
	$maintenance=1;
	if(strlen($CONFIG['maintenance_datetime'])){
		$maintenance=0;
        list($start,$stop)=preg_split('/[\|\;]/',$CONFIG['maintenance_datetime'],2);
        $starttime=strtotime($start);
        $stoptime=strtotime($stop);
        $ctime=time();
        if(isNum($starttime) && isNum($stoptime)){
        	if($ctime > $starttime && $ctime < $stoptime){$maintenance=1;}
		}
		elseif(isNum($starttime) && $ctime > $starttime){$maintenance=1;}
	}
	if($maintenance==1){
		echo underMaintenance($CONFIG['maintenance']);
		exit;
	}
}
//Check for xml posts and parse them out...
unset($xmlpost);
if(isset($GLOBALS['HTTP_RAW_POST_DATA']) && strlen($GLOBALS['HTTP_RAW_POST_DATA']) && preg_match('/^\<\?xml\ /i',trim($GLOBALS['HTTP_RAW_POST_DATA']))){
	$xmlpost=trim($GLOBALS['HTTP_RAW_POST_DATA']);
}
elseif(isset($_REQUEST['xml']) && strlen($_REQUEST['xml']) && preg_match('/^\<\?xml /i',trim($_REQUEST['xml']))){
	$xmlpost=trim($GLOBALS['HTTP_RAW_POST_DATA']);
}
if(isset($xmlpost)){
	//set type
	$_REQUEST['_xmlrequest_type']=preg_match('/\<soap/is',$xmlpost)?'soap':'xml';
	//convert to array
    $_REQUEST['_xmlrequest_array']=xml2Array($xmlpost);
    $_REQUEST['_xmlrequest_raw']=$xmlpost;
}

//remind Me Form?
if(isset($_REQUEST['_remind']) && $_REQUEST['_remind']==1 && isset($_REQUEST['email'])){
	if(!isEmail($_REQUEST['email'])){
		echo '<h4 class="w_danger"><span class="icon-warning w_warning"></span> Invalid email address.</h4>'."\n";
		echo ' Please enter a valid email address.'."\n";
		exit;
    }
	$ruser=getDBRecord(array('-table'=>'_users','email'=>$_REQUEST['email']));
	if(!is_array($ruser)){
		echo '<h4 class="w_danger"><span class="icon-warning w_warning w_bigger"></span> Invalid account.</h4>'."\n";
		echo "The email address you entered does not have an account with us.";
		exit;
    }
    else{
		$ruser['apikey']=encodeUserAuthCode($ruser['_id']);
		$rtime=time();
		$salt='1A2K66RX94lobdRBRNzp3WBS9RQDzrIRXvIrtxmmmHXysj8cfJQVx89dyR8AaOrurFcjpxjN3BJabcCh0VNbtnHB3vMxUUOyEsf5G39A02-2y2fXyonJJnRGGucl5';
		$auth=encrypt("{$ruser['username']}:{$rtime}:{$ruser['apikey']}",$salt);
		$dauth=decrypt($auth,$salt);
		//send the email.
		$to=$ruser['email'];
		$sitename=isset($CONFIG['reminder_site_name'])?$CONFIG['reminder_site_name']:$_SERVER['HTTP_HOST'];
		$fromname=isset($CONFIG['reminder_from_name'])?$CONFIG['reminder_from_name']:$_SERVER['HTTP_HOST'].' Team';
		$subject="Remind request from ".html_entity_decode($sitename);
		$message="Hi there!<p>We received a request to remind you of your {$sitename}  login information, located below: </p>";
		$message .= '<p>Your Username: '. $ruser['username']. "<br>".PHP_EOL;
		$pw=userIsEncryptedPW($ruser['password'])?userDecryptPW($ruser['password']):$ruser['password'];
		if(isset($CONFIG['authldap']) || isset($CONFIG['authldaps'])){
			$message .= 'Your password is your LDAP password'. PHP_EOL;
		}
		else{
			$pw=substr($pw,0,2);
			$message .= 'Your Password starts with "'.$pw.'"'. PHP_EOL;
		}
		$href=userGetTempAuthLink($ruser);
		$minutes=userGetTempAuthLinkTimout();
		$message .= '<p>You can also <a href="'.$href.'">click here</a> to log in automatically (link expires in '.$minutes.' minutes)</p>';
		$message .= '<p>Once you login to your account, please change your password.</p>';
		$message .= "<p>If you didn't ask to change your password, don't worry! Your password is still safe and you can ignore this email.</p>";
		$message .= "<p>Best regards,</p><p>{$fromname}</p>";
		//clear out errors
		@trigger_error("");
		//attempt to send the email
		if(isset($CONFIG['smtp'])){
			$sendopts=[];
			if(isset($CONFIG['phpmailer'])){
            	loadExtras('phpmailer');
            	$sendopts=array('to'=>$to,'subject'=>$subject,'message'=>$message,'smtp'=>$CONFIG['smtp']);
            	if(isset($CONFIG['smtpuser'])){$sendopts['smtpuser']=$CONFIG['smtpuser'];}
				if(isset($CONFIG['smtppass'])){$sendopts['smtppass']=$CONFIG['smtppass'];}
				if(isset($CONFIG['smtpport'])){$sendopts['smtpport']=$CONFIG['smtpport'];}
				if(isset($CONFIG['email_from'])){$sendopts['from']=commonEmailFrom();}
				if(isset($CONFIG['email_encrypt'])){$sendopts['encrypt']=$CONFIG['email_encrypt'];}
				if(isset($CONFIG['email_debug'])){$sendopts['maildebug']=1;}
				$sendopts['ok']=phpmailerSendMail($sendopts);
			}
			else{
				$sendopts=array('to'=>$to,'subject'=>$subject,'message'=>$message);
				$sendopts['ok']=wasqlMail(array('to'=>$to,'subject'=>$subject,'message'=>$message));
			}
			if($sendopts['ok']==true || (isNum($sendopts['ok']) && $sendopts['ok']==1)){
				echo '<h4 class="w_success"><span class="icon-mark w_success w_bigger"></span> Account found!</h4>'."\n";
				echo 'We have sent your login information to ' . $ruser['email'];
				exit;
            }
            else{
				echo '<h4 class="w_danger"><span class="icon-warning w_warning w_bigger"></span> Technical failure.</h4>'."\n";
				echo 'Due to technical errors, we were unable to send you a reminder.<br />'."\n";
				echo printValue($sendopts['ok']);
				exit;
            }
        }
		else{
			$headers = "From: ".$_SERVER['HTTP_HOST']." <no-reply@".$_SERVER['UNIQUE_HOST'].">\r\n";
			$headers .= "X-Mailer: WaSQL PHP/".phpversion();
			$headers .= "MIME-Version: 1.0\r\n";
			$headers .= "Content-type: text/html; charset=iso-8859-1\r\n";
			if(@mail($ruser['email'], $subject, $message, $headers)){
				echo '<h4 class="w_success"><span class="icon-mark w_success w_bigger"></span> Account found!</h4>'."\n";
				echo 'We have sent your login information to ' . $ruser['email'];
				exit;
            }
            else{
				echo '<h4 class="w_danger"><span class="icon-warning w_warning w_bigger"></span> Technical failure.</h4>'."\n";
				echo 'Due to technical errors, we were unable to send you a reminder.<br />'."\n";
				exit;
            }
		}
    }
	echo '<h4 class="w_danger"><span class="icon-warning w_warning w_bigger"></span> Invalid request.</h4>'."\n";
	echo 'We did not understand your request.'."\n";
	exit;
}
//require user to be logged in if the site is stage.
global $USER;
if(isAjax() && isUser()){
    //facebook functions
	if(isset($_REQUEST['_fbupdate'])){
    	$str=decodeBase64($_REQUEST['_fbupdate']);
    	list($id,$email)=preg_split('/\:/',$str,2);
    	$query="update _users set facebook_id='".databaseEscapeString($id)."',facebook_email='".databaseEscapeString($email)."' where _id={$USER['_id']}";
    	executeSQL($query);
    	echo buildOnLoad("facebook_id='".addslashes($id)."';facebook_email='".addslashes($email)."';facebookLinked();");
    	exit;
	}
	elseif(isset($_REQUEST['_fblink'])){
    	$str=decodeBase64($_REQUEST['_fblink']);
    	list($id,$email)=preg_split('/\:/',$str,2);
    	$query="update _users set facebook_id='".databaseEscapeString($id)."',facebook_email='".databaseEscapeString($email)."' where _id={$USER['_id']}";
    	executeSQL($query);
    	echo buildOnLoad("facebook_id='".addslashes($id)."';facebook_email='".addslashes($email)."';facebookLinked();");
    	exit;
	}
	if(isset($_REQUEST['_wpass']) && isNum($_REQUEST['_wpass'])){
		echo wpassInfo($_REQUEST['_wpass']);
		exit;
	}
	if(isset($_REQUEST['_formname']) && $_REQUEST['_formname']=='_wpass_addedit'){
		$ok=processActions();
        	exit;
	}
}
if(!isUser() && isset($CONFIG['access']) && strtolower($CONFIG['access']) == 'user'){
    indexUserAccess();
    exit;
}
elseif(isDBStage() && !isUser() && (!isset($CONFIG['access']) || strtolower($CONFIG['access']) != 'all')){
    indexUserAccess();
    exit;
}

//redraw states field where country=CA .. _redraw=_users:states&opt_0=country&val_0=CA
if(isAjax() && isset($_REQUEST['_redraw'])){
	list($tablename,$fieldname)=preg_split('/\:/',$_REQUEST['_redraw'],2);
	$att=array();
	foreach($_REQUEST as $key=>$val){
        if(preg_match('/^opt\_([0-9]+)$/',$key,$m)){
            $field=$val;
            $_REQUEST[$field]=$_REQUEST["val_{$m[1]}"];
		}
		elseif(preg_match('/^att\_(.+)$/',$key,$m)){
			$att[$m[1]]=$val;
		}
	}
	if(isset($att['data-value']) && !strlen($att['value'])){$att['value']=$att['data-value'];}
 	echo buildFormField($tablename,$fieldname,$att);
	exit;
}
//execute SQL Preview
if(isAjax() && isAdmin() && (isset($_REQUEST['_sqlpreview_']) || isset($_REQUEST['_queryid_']))){
	if(isset($_REQUEST['_sqlpreview_'])){$cmd=trim($_REQUEST['_sqlpreview_']);}
	elseif(isNum($_REQUEST['_queryid_'])){
		$rec=getDBRecord(array('-table'=>"_queries",'_id'=>$_REQUEST['_queryid_']));
		if(is_array($rec)){
			$cmd=$rec['query'];
			if($_REQUEST['explain']){$cmd = "EXPLAIN\r\n".$cmd;}
		}
	}
	if(stringContains($_REQUEST['ajaxid'],'centerpop')){
		echo '<div class="w_centerpop_title">Preview</div>'."\n";
	}
	if($_REQUEST['view']){
		echo '<div class="w_centerpop_content" style="height:300px;overflow:auto;width:500px;">'."\n";
		echo preg_replace('/^Explain/i','',$cmd);
		echo '</div>'."\n";
		exit;
	}
	$cmd=trim($cmd);
	$singleline=preg_replace('/[\r\n]+/',' ',$cmd);
	if(preg_match('/^(select|show|explain)\ /is',$singleline)){
		if(preg_match('/^(select|show)\ /is',$singleline)){
			echo '<div class="w_centerpop_content" style="height:300px;overflow:auto;">'."\n";
			$recs=getDBRecords(array('-query'=>'explain '.$cmd));
			if(!is_array($recs) && strlen($recs)){
				echo $recs;
				echo '</div>'."\n";
        		exit;
			}
			elseif(isset($recs[0]['sql_error'])){
				echo $recs[0]['sql_error'];
				echo '</div>'."\n";
        		exit;
			}
			echo listDBResults($cmd,array('-hidesearch'=>1,'-limit'=>1000));
			echo '</div>'."\n";
        	exit;
		}
		else{
            echo '<div class="w_centerpop_content">'."\n";
           	echo listDBResults($cmd,array('-hidesearch'=>1,'-limit'=>1000));
            echo '<div class="w_pad" style="width:500px;">'."\n";
			echo preg_replace('/^Explain/i','',$cmd);
			echo '</div>'."\n";
			echo '</div>'."\n";
        	exit;
		}

    }
	else{
		echo 'Must be a select statement<hr size="1">'."[{$cmd}]";
        echo '</div>'."\n";
        exit;
	}
	echo '</div>'."\n";
	exit;
}
//if the requested url ends with a slash, look for an existing index file and use it.
$_REQUEST['_view']=preg_replace('/\/$/','',$_REQUEST['_view']);
//check for apps
if(preg_match('/apps\/(.+)/i',$_REQUEST['_view'],$m)){
	echo includeApp($m[1]);
	exit;
}
$rec=getDBRecord(array('-table'=>'_pages','-fields'=>"_id,name",'name'=>databaseEscapeString($_REQUEST['_view'])));
if(!is_array($rec)){
	if(isset($_SERVER['REQUEST_URI']) && preg_match('/\/$/',$_SERVER['REQUEST_URI'])){
    	$exts=array('htm','html','php');
    	foreach($exts as $ext){
			$cfile="{$_SERVER['DOCUMENT_ROOT']}{$_SERVER['REQUEST_URI']}/index.{$ext}";
			$cfile=preg_replace('/\/+/','/',$cfile);
			if(is_file($cfile)){
				if($ext=='php'){
					$phpdata=getFileContents($cfile);
					echo evalPHP($phpdata);
                }
                else{readfile($cfile);}
				exit;
            }
        }
	}
	//look for local files - used them if they exist
	if(isset($_REQUEST['_view']) && strlen($_REQUEST['_view'])){
		$exts=array('','htm','html','php','js','css','txt','ttf','eot','svg','otf','woff');
		foreach($exts as $ext){
			if(isset($_SERVER['REQUEST_URI']) && preg_match('/\/$/',$_SERVER['REQUEST_URI'])){
				$cfile="{$_SERVER['DOCUMENT_ROOT']}{$_SERVER['REQUEST_URI']}/{$_REQUEST['_view']}.{$ext}";
			}
			else{
            	$cfile="{$_SERVER['DOCUMENT_ROOT']}/{$_REQUEST['_view']}.{$ext}";
			}
			$cfile=preg_replace('/\/+/','/',$cfile);
			$cfile=preg_replace('/\.+$/','',$cfile);
			$ext=getFileExtension($cfile);
			if(is_file($cfile)){
				switch($ext){
					case 'js':header("Content-type: text/javascript");break;
					case 'css':header("Content-type: text/css");break;
					case 'ttf':header("Content-type: application/font-sfnt");break;
					case 'eot':header("Content-type: application/vnd.ms-fontobject");break;
					case 'svg':header("Content-type: image/svg+xml");break;
					case 'otf':header("Content-type: application/font-sfnt");break;
					case 'woff':header("Content-type: application/font-woff");break;
					default:
						$ctype=getFileContentType($cfile);
						header("Content-type: {$ctype}");
						break;
				}
				if($ext=='php'){
					echo evalPHP(getFileContents($cfile));
                }
                else{readfile($cfile);}
				exit;
            }
        }
	}
}
set_error_handler("wasqlErrorHandler",E_ALL);
global $CONFIG;
//Handle file uploads
if(isset($_SERVER['CONTENT_TYPE']) && preg_match('/multipart/i',$_SERVER['CONTENT_TYPE']) && is_array($_FILES) && count($_FILES) > 0){
 	if(isset($CONFIG['processFileUploads']) && $CONFIG['processFileUploads']=='off'){}
 	elseif(isset($_REQUEST['processFileUploads']) && $_REQUEST['processFileUploads']=='off'){}
 	else{
		//filemanager will have _dir and _menu
		if(isset($_REQUEST['_dir']) && isset($_REQUEST['_menu'])){processFileUploads();}
		//form submit will have _table and _action
		elseif(isset($_REQUEST['_table']) && isset($_REQUEST['_action']) && (isUser() || in_array(strtoupper($_REQUEST['_action']),array('ADD','FORMS')))){processFileUploads();}
		//else{echo printValue($_REQUEST);exit;}
	}
}
//process actions
if(isset($_REQUEST['_action'])){
	$ok=processActions();
}
//	Build in API calls - requires the user to be logged in (via apikey)
if(isset($_REQUEST['apimethod']) && strlen($_REQUEST['apimethod'])){
	if(!isUser()){
		header('Content-type: text/xml');
		echo xmlHeader(array('version'=>'1.0','encoding'=>'utf-8'));
		$error=xmlEncodeCDATA("User Authentication Failed for {$_REQUEST['username']}".printValue($_REQUEST));
		echo "<result>\r\n";
		echo "	<fatal_error>{$error}</fatal_error>\r\n";
		echo "</result>\r\n";
		exit;
    }
	//only allow administrators to use postedit
	if(1==2 && !isAdmin()){
		$user=ucwords(xmlEncodeCDATA($USER['username']));
		header('Content-type: text/xml');
		echo xmlHeader(array('version'=>'1.0','encoding'=>'utf-8'));
		$error=xmlEncodeCDATA("{$user}, you do not have sufficient rights. Sorry.");
		echo "<result>\r\n";
		echo "	<fatal_error>{$error}</fatal_error>\r\n";
		echo "</result>\r\n";
		exit;
    }
	switch(strtolower($_REQUEST['apimethod'])){
		case 'posteditsha':
			$tables=array('_pages','_templates','_triggers');
			if(strlen($_REQUEST['postedittables'])){
				$moretables=preg_split('/[\,\;\:]+/',$_REQUEST['postedittables']);
				foreach($moretables as $mtable){
					if(isDBTable($mtable)){
						//require name field
						$finfo=getDBFieldInfo($mtable,1);
						if(isset($finfo['name'])){
							array_push($tables,$mtable);
						}
					}
                }
            }
            //get the fields
            $params=array();
            foreach($tables as $table){
            	$finfo=getDBFieldInfo($table,1);
            	$fields=array();
            	foreach($finfo as $field=>$info){
            		if(isWasqlField($field)){continue;}
            		if(in_array($table,array('_pages','_templates')) && preg_match('/^(template|name|css_min|js_min)$/i',$field)){continue;}
            		if(in_array($info['_dbtype'],array('blob','text'))){
            			$fields[]=$field;
            		}
            	}
            	if(!count($fields)){continue;}
            	$params[$table]=$fields;
            }
			//return xml of pages and templates
			header('Content-type: application/json');
			echo postEditSha($params);
			exit;
		break;
		case 'posteditxmlfromjson':
			if(strlen($_REQUEST['json'])){
				$json=json_decode($_REQUEST['json'],true);
				if(is_array($json)){
					header('Content-type: text/xml');
					echo postEditXmlFromJson($json);
				}
				else{
					echo "Error: POSTEDITXMLFROMJSON json is invalid".printValue($_REQUEST);
				}
            }
            else{
            	echo "Error: POSTEDITXMLFROMJSON request is invalid".printValue($_REQUEST);
            }
            exit;
		break;
		case 'posteditxml':
			//return xml of pages and templates
			$tables=array('_pages','_templates','_triggers');
			if(strlen($_REQUEST['postedittables'])){
				$moretables=preg_split('/[\,\;\:]+/',$_REQUEST['postedittables']);
				foreach($moretables as $mtable){
					if(isDBTable($mtable) && !in_array($mtable,$tables)){array_push($tables,$mtable);}
                    }
                }
			header('Content-type: text/xml');
			$dbname=isset($_REQUEST['dbname'])?$_REQUEST['dbname']:'';
			$encoding=isset($_REQUEST['encoding'])?$_REQUEST['encoding']:'';
			echo postEditXml($tables,$dbname,$encoding);
			exit;
		break;
		case 'posteditnew':
			//workon --new-page / --new-template
			while(ob_get_level()){ob_end_clean();}
			header('Content-type: application/json');
			echo json_encode(postEditNew($_REQUEST),JSON_INVALID_UTF8_SUBSTITUTE);
			exit;
		break;
		case 'posteditupload':
			//upload
			header('Content-type: text/plain');
			echo "PostEdit Upload:\n";
			echo printValue($_REQUEST) . printValue($_FILES);
			exit;
			break;
		case 'posteditlist':
			//list files in a specific path off of document root
			header('Content-type: text/plain');
			$listdir="{$_SERVER['DOCUMENT_ROOT']}/{$_REQUEST['_path']}";
			$files=listFiles($listdir);
			sort($files);
			foreach($files as $file){
				$afile="{$listdir}/{$file}";
				if(is_dir($afile) || is_link($afile)){continue;}
				echo "{$file}\n";
            }
			exit;
			break;
    }
}

//Preload?
if(isset($CONFIG['preload'])){
	if(is_file($CONFIG['preload'])){
		loadExtras($CONFIG['preload']);
    }
	else{
    	$ok=includePage($CONFIG['preload']);
    	if(!isNum($ok) && strlen($ok)){
            echo $ok;
            exit;
		}
	}
}
//get page record
if(!isset($_REQUEST['_view']) || strlen($_REQUEST['_view'])==0){
	abort("No Page View Specified<br>\n" . printValue($_REQUEST));
}
//check for mobile_index in config file if the client device is a mobile device
if(isset($CONFIG['mobile_index']) && isMobileDevice() && !isset($_REQUEST['_template']) && preg_match('/^(1|index)$/i',$_REQUEST['_view'])){
	//make sure the page exists first
	$qopts=array(
		'-table'=>'_pages',
		'-fields'=>'_id,name'
	);
	if(isNum($CONFIG['mobile_template'])){$qopts['_id']=$CONFIG['mobile_index'];}
	else{$qopts['name']=$CONFIG['mobile_index'];}
	$r=getDBRecords($qopts);
	if(isNum($r[0]['_id'])){
		$_REQUEST['_view']=$r[0]['name'];
	}
}
//check for mobile_template in config file if the client device is a mobile device
if(isset($CONFIG['mobile_template']) && isMobileDevice() && !isset($_REQUEST['_template'])){
	$qopts=array(
		'-table'=>'_templates',
		'-fields'=>'_id'
	);
	if(isNum($CONFIG['mobile_template'])){$qopts['_id']=$CONFIG['mobile_template'];}
	else{$qopts['name']=$CONFIG['mobile_template'];}
	$r=getDBRecords($qopts);
	if(isNum($r[0]['_id'])){
		$_REQUEST['_template']=$r[0]['_id'];
	}
}

/* Determine the page to view:
		1. check for permalink field
		2. check for name field match
		3. check for _id field match
*/
checkDBTableSchema('_pages');
$view=databaseEscapeString($_REQUEST['_view']);
$_REQUEST['_viewfield']='body';
if(stringContains($view,'.') && !stringBeginsWith('.well-known/')){
	$ext=getFileExtension($_REQUEST['_view']);
	if(in_array($ext,array('xml','json','csv','phtm'))){
		$view=getFileName($_REQUEST['_view'],1);
		//$view=preg_replace('/\.phtm$/i','',$view);
		$pagefields=getDBFields('_pages');
		if(in_array($ext,$pagefields)){
	     	$_REQUEST['_viewfield']=strtolower($ext);
		}
	}
}
$getopts=array(
	'-table'=>'_pages',
	'-notimestamp'=>1,
	'-where'=>"permalink = '{$view}' or name = '{$view}'"
);
$recs=getDBRecords($getopts);
if(is_array($recs)){
	if(count($recs)==1){
		$PAGE=$recs[0];
	}
	else{
    	//permalink first, then name, then id
    	$found=0;
    	foreach($recs as $rec){
            if(strlen($rec['permalink']) && strtolower($rec['permalink'])==strtolower($view)){
                $PAGE=$rec;
                $found=1;
                break;
			}
		}
		if($found==0){
            foreach($recs as $rec){
	            if(strlen($rec['name']) && strtolower($rec['name'])==strtolower($view)){
	                $PAGE=$rec;
	                $found=1;
	                break;
				}
			}
		}
		if($found==0 && isNum($view)){
            foreach($recs as $rec){
            	if($rec['_id']==$view){
                	$PAGE=$rec;
                	$found=1;
                	break;
				}
			}
		}
	}
}

//default to passthru
global $PASSTHRU;
$PASSTHRU=array();
$passthru=1;
if(!isset($CONFIG['passthru'])){
	$CONFIG['passthru']=1;
}
switch(strtolower($CONFIG['passthru'])){
	case 0:
	case 'false':
		$passthru=0;
	break;
}
//Check for  /page/a/b/c  /a/b/c/d/e/f
if(!is_array($PAGE) && isset($CONFIG['redirect_page'])){
	$parts=preg_split('/\/+/',$view);
	//remove all parts before $view and set passthru
	$stripped=0;
	$tmp=array();
	foreach($parts as $part){
        $part=trim($part);
        if($part==$view){
			$stripped=1;
			continue;
		}
		if($stripped){$tmp[]=$part;}
	}
	$_REQUEST['passthru']=$PASSTHRU=$tmp;
	$view=includePage($CONFIG['redirect_page'],array('redirect_page'=>$parts));
	$view=trim($view);
	$_REQUEST['_view']=$view;
	$getopts=array(
		'-table'=>'_pages',
		'-notimestamp'=>1,
		'-where'=>"permalink = '{$view}' or name = '{$view}'"
	);
	if(isNum($view)){
    	$getopts['-where'] = "_id={$view}";
	}
	$recs=getDBRecords($getopts);
	if(is_array($recs)){
		if(count($recs)==1){
			$PAGE=$recs[0];
		}
		else{
    		//permalink first, then name, then id
    		$found=0;
    		foreach($recs as $rec){
            	if(isset($rec['permalink']) && strlen($rec['permalink']) && strtolower($rec['permalink'])==strtolower($view)){
                	$PAGE=$rec;
                	$found=1;
                	break;
				}
			}
			if($found==0){
            	foreach($recs as $rec){
	            	if(isset($rec['name']) && strlen($rec['name']) && strtolower($rec['name'])==strtolower($view)){
	                	$PAGE=$rec;
	                	$found=1;
	                	break;
					}
				}
			}
			if($found==0 && isNum($view)){
            	foreach($recs as $rec){
	            	if($rec['_id']==$view){
	                	$PAGE=$rec;
	                	$found=1;
	                	break;
					}
				}
			}
		}
	}
}

if(!is_array($PAGE) && stringContains($view,'/') && $passthru==1){
	$parts=preg_split('/\/+/',$view);
	$view=array_shift($parts);
	$_REQUEST['_view']=$view;
	$_REQUEST['passthru']=$PASSTHRU=$parts;
	$getopts=array(
		'-table'=>'_pages',
		'-notimestamp'=>1,
		'-where'=>"permalink = '{$view}' or name = '{$view}'"
	);
	if(isNum($view)){
    	$getopts['-where'] = "_id={$view}";
	}
	$recs=getDBRecords($getopts);
	if(is_array($recs)){
		if(count($recs)==1){
			$PAGE=$recs[0];
		}
		else{
    		//permalink first, then name, then id
    		$found=0;
    		foreach($recs as $rec){
            	if(strlen($rec['permalink']) && strtolower($rec['permalink'])==strtolower($view)){
                	$PAGE=$rec;
                	$found=1;
                	break;
				}
			}
			if($found==0){
            	foreach($recs as $rec){
	            	if(strlen($rec['name']) && strtolower($rec['name'])==strtolower($view)){
	                	$PAGE=$rec;
	                	$found=1;
	                	break;
					}
				}
			}
			if($found==0 && isNum($view)){
            	foreach($recs as $rec){
	            	if($rec['_id']==$view){
	                	$PAGE=$rec;
	                	$found=1;
	                	break;
					}
				}
			}
		}
	}
}
//if errorpage is set in config.xml and page is missing then go to error page and set errorpage
if(!is_array($PAGE) && isset($CONFIG['missing_page'])){
	$_REQUEST['missing_page']=$_REQUEST['_view'];
	if(is_numeric($CONFIG['missing_page'])){
		$PAGE=getDBRecord(array('-table'=>'_pages','-notimestamp'=>1,'_id'=>$CONFIG['missing_page']));
	}
	else{
		$PAGE=getDBRecord(array('-table'=>'_pages','-notimestamp'=>1,'name'=>$CONFIG['missing_page']));
	}
}
//custom 404
if(!is_array($PAGE) && isset($CONFIG['page_404'])){
	header("Location: /{$CONFIG['page_404']}", true, 404);
	if(is_numeric($CONFIG['page_404'])){
		$PAGE=getDBRecord(array('-table'=>'_pages','-notimestamp'=>1,'_id'=>$CONFIG['page_404']));
	}
	else{
		$PAGE=getDBRecord(array('-table'=>'_pages','-notimestamp'=>1,'name'=>$CONFIG['page_404']));
	}
}
if(isset($PAGE['_app']) && strlen($PAGE['_app'])){
	$PAGE['_app']=json_decode($PAGE['_app'],true);if(!isset($PAGE['_app']['key'])){$ok=wasqlAKF(1);}else{$appinfo=wasqlAKD($PAGE['_app']['key']);if(!isset($appinfo['app_id']) || strtolower($appinfo['app_name']) != strtolower($PAGE['name'])){$ok=wasqlAKF(1);}else{foreach($appinfo as $k=>$v){$PAGE['_app'][$k]=$v;}if(isset($appinfo['expire_date']) && date('Ymd') > $appinfo['expire_date']){$PAGE['_app']['expired']=true;}else{$PAGE['_app']['expired']=false;}if($PAGE['_app']['type']=='temp' && $PAGE['_app']['expired']){$ok=wasqlAKF(2);}}}
}
if(!is_array($PAGE)){
	if(isset($CONFIG['missing_template'])){
		$tid=$CONFIG['missing_template'];
		if(isNum($tid)){
			$TEMPLATE=getDBRecord(array('-table'=>'_templates','-notimestamp'=>1,'_id'=>$tid));
		}
		else{
			$TEMPLATE=getDBRecord(array('-table'=>'_templates','-notimestamp'=>1,'name'=>$tid));
		}
		if(is_array($TEMPLATE)){
			wasqlSetMinify();
			if(strlen(trim($TEMPLATE['functions']))){
				$ok=includeDBOnce(array('-table'=>'_templates','-field'=>'functions','-where'=>"_id={$TEMPLATE['_id']}"));
				if(!isNum($ok) && strlen(trim($ok))){echo $ok;}
	        }
			$htm=$TEMPLATE['body'];
			//show the page
			$PAGE['body']='No page found';
			$htm=evalPHP($htm);
    			$htm=str_replace('@self(body)',$PAGE['body'],$htm);
    			$htm = evalPHP($htm);
    			echo trim($htm);
    			unset($htm);
    			echo $wasql_debugValueContent;
    			exit;
		}
		else{
			$PAGE=getDBRecord(array('-table'=>'_pages','name'=>'index'));
			if(!isset($PAGE['_id'])){
				header("HTTP/1.1 404 Not Found");
	    		abort('No page found (3)');
			}
		}
	}
	else{
		header("HTTP/1.1 404 Not Found");
    		abort('No page found');
	}
}
global $TEMPLATE;
if(is_array($PAGE) && $PAGE['_id'] > 0){
	//ignore viewfield if blank
	if(strlen(trim($PAGE[$_REQUEST['_viewfield']]))==0){
          	$_REQUEST['_viewfield']='body';
	}
	//determine Content-type
	if(!headers_sent()){
		if(strtolower($PAGE['name'])=='css'){header("Content-type: text/css");}
		elseif(strtolower($PAGE['name'])=='js'){header("Content-type: text/javascript");}
		else{
          	switch($_REQUEST['_viewfield']){
               	case 'xml':header("Content-type: text/xml; charset=utf-8");break;
               	case 'json':header("Content-type: application/json; charset=utf-8");break;
               	case 'csv':header("Content-type: text/csv; charset=utf-8");break;
               	default:
					header("Content-type: text/html; charset=utf-8");
				break;
			}
		}
	}
	$tid=1;
	if(isset($_REQUEST['template'])){$_REQUEST['_template']=$_REQUEST['template'];}
	if(isset($_REQUEST['_template']) && $_REQUEST['_template']==0){unset($_REQUEST['_template']);}
	if(isAjax() && !isset($_REQUEST['_template']) && strtoupper($_SERVER['REQUEST_METHOD'])=='GET'){
		//default to the first template (blank) if the request is ajax and the request not a post
		$tid=1;
	}
	elseif(isset($_REQUEST['_template']) && strlen($_REQUEST['_template'])){
		if(strtolower($_REQUEST['_template'])=='user' && isNum($USER['template'])){
        	$tid=$USER['template'];
		}
		else{
			$tid=$_REQUEST['_template'];
		}
	}
	elseif(isset($_SERVER['_template']) && strlen($_SERVER['_template'])){$tid=$_SERVER['_template'];}
	elseif(strtolower($_SERVER['SUBDOMAIN']) != 'www' && getDBCount(array('-table'=>'_templates','name'=>$_SERVER['SUBDOMAIN']))){
    	$tid=$_SERVER['SUBDOMAIN'];
	}
	elseif($_REQUEST['_viewfield'] != 'body'){$tid=1;}
	elseif(isset($PAGE['template']) && strlen($PAGE['template'])){$tid=$PAGE['template'];}
	elseif(isset($PAGE['_template']) && strlen($PAGE['_template'])){$tid=$PAGE['_template'];}
	if(!strlen($tid)){
		if(isset($PAGE['template']) && strlen($PAGE['template'])){$tid=$PAGE['template'];}
		elseif(isset($PAGE['_template']) && strlen($PAGE['_template'])){$tid=$PAGE['_template'];}
		else{$tid=1;}
	}
	$getopts=array('-table'=>'_templates','-notimestamp'=>1);
	if(isNum($tid)){$getopts['_id']=$tid;}
	else{$getopts['name']=$tid;}
	$TEMPLATE=getDBRecord($getopts);
	//set minify array
	wasqlSetMinify(0);
	if(isset($PAGE['_counter']) && isNum($PAGE['_id'])){
        $ok=executeSQL("update _pages set _counter=_counter+1 where _id={$PAGE['_id']}");
	}
	if($PAGE['_cache']==1 && !isUser() && count($_REQUEST)==2){
		$progpath=dirname(__FILE__);
		$cachefile="{$progpath}/temp/cachedpage_{$CONFIG['dbname']}_{$PAGE['_id']}_{$PAGE['_template']}.htm";
		if(is_file($cachefile)){
			$cdate=strlen($PAGE['_edate'])?$PAGE['_edate']:$PAGE['_cdate'];
			header('X-Cached: '.$cdate);
			if($ext=='php'){
				$phpdata=getFileContents($cachefile);
				echo evalPHP($phpdata);
            }
            else{readfile($cachefile);}
			exit;
		}
	}
	//Load template Functions
	if(strlen(trim($TEMPLATE['functions']))){
		$ok=includeDBOnce(array('-table'=>'_templates','-field'=>'functions','-where'=>"_id={$TEMPLATE['_id']}"));
		if(!isNum($ok) && strlen(trim($ok))){echo $ok;}
    }
    //load page functions
    if(strlen(trim($PAGE['functions']))){
		$iopts=array('-table'=>'_pages','-field'=>'functions','-where'=>"_id={$PAGE['_id']}");
		$ok=includeDBOnce($iopts);
		if(strlen($ok) > 3){echo $ok;}
    }
	unset($tid);
	$viewfield=isset($_REQUEST['_viewfield'])?$_REQUEST['_viewfield']:'body';
	$controller=strlen(trim($PAGE['controller']))?trim($PAGE['controller']):'';
	//check for markdown
	if(isset($PAGE['markdown']) && $PAGE['markdown']==1){
		loadExtras('markdown');
		$PAGE[$viewfield]=markdown2Html($PAGE[$viewfield]);
		$PAGE[$viewfield]=str_replace('&lt;','<',$PAGE[$viewfield]);
		$PAGE[$viewfield]=str_replace('&gt;','>',$PAGE[$viewfield]);
	}
	//add controller before viewfield content
	$htm='';
	if($viewfield=='body'){
		$htm=$TEMPLATE['body'];
		$htm=str_replace('@self(body)',$PAGE[$viewfield],$htm);
		$htm=evalPHP(array($htm));
	}
	else{$htm=$PAGE[$viewfield];}
	$htm=evalPHP(array($controller,$htm));
	//check for translate tags
	$htm=processTranslateTags($htm);
	//check for chartjs tags
	$htm=commonProcessChartjsTags($htm);
	//check for datalist tags
	$htm=commonProcessDBListRecordsTags($htm);
	//check for post process
	if(isset($TEMPLATE['post_render']) && function_exists($TEMPLATE['post_render'])){
		$htm=call_user_func($TEMPLATE['post_render'],$htm);
	}
	if(isset($PAGE['post_render']) && function_exists($PAGE['post_render'])){
		$htm=call_user_func($PAGE['post_render'],$htm);
	}
	echo trim($htm);
	echo $wasql_debugValueContent;
	if(isset($CONFIG['includes']) && is_array($CONFIG['includes'])){
		foreach($CONFIG['includes'] as $lang=>$afiles){
			foreach($afiles as $afile){
				//unlink($afile);
			}
		}
	}
	//template_tracking
	if(!isset($CONFIG['template_tracking']) || $CONFIG['template_tracking']==1){
    	//update _adate,_auser, and _aip in the templates table
		$updateopts=array(
			'-table'	=> "_templates",
			'-where'	=> "_id={$TEMPLATE['_id']}",
			'-noupdate'	=> 1,
		);
		if(is_array($TEMPLATE)){
			if(in_array('_aip',array_keys($TEMPLATE))){
				$updateopts['_aip']=$_SERVER['REMOTE_ADDR'];
			}
			if(in_array('_auser',array_keys($TEMPLATE)) && isset($USER['_id']) && isNum($USER['_id'])){
				$updateopts['_auser']=$USER['_id'];
			}
			if(in_array('_adate',array_keys($TEMPLATE))){
				$updateopts['_adate']='current_timestamp()';
			}
		}
		if(count($updateopts) > 3){
			$ok=editDBRecord($updateopts);
	     }
	}
	if(!isset($CONFIG['page_tracking']) || $CONFIG['page_tracking']==1){
	    //update _aip, _auser, _amem, and  _adate in pages table
	    $updateopts=array(
			'-table'=>'_pages',
			'-where'=>"_id={$PAGE['_id']}",
			'-noupdate'	=> 1,
		);
		if(in_array('_amem',array_keys($PAGE))){
			$updateopts['_amem']=getMemoryUsage(0);
		}
		if(in_array('_aip',array_keys($PAGE))){
			$updateopts['_aip']=$_SERVER['REMOTE_ADDR'];
		}
		if(in_array('_auser',array_keys($PAGE)) && isNum($USER['_id'])){
			$updateopts['_auser']=$USER['_id'];
		}
		if(in_array('_adate',array_keys($PAGE))){
			$updateopts['_adate']='current_timestamp()';
		}
		//update the _env int the _pages table if it exists
		if(in_array('_env',array_keys($PAGE))){
			$updateopts['_env']=getRemoteEnv();
		}
		if(count($updateopts) > 3){
			$ok=editDBRecord($updateopts);
	    }
	}
	if(!isset($CONFIG['user_tracking']) || $CONFIG['user_tracking']==1){
	    //update _apage in users table
	    if(isNum($USER['_id']) && $USER['_id'] > 0){
		    $updateopts=array(
				'-table'=>'_users',
				'-where'=>"_id={$USER['_id']}",
				'-noupdate'	=> 1,
			);
			if(in_array('_apage',array_keys($USER))){
				$updateopts['_apage']=$PAGE['_id'];
			}
			if(count($updateopts) > 3){
				$ok=editDBRecord($updateopts);
		    }
		}
	}
	exit;
}
else{
	$PAGE=array('body'=>"PAGE NOT FOUND" . printValue($_REQUEST));
	if(isset($CONFIG['missing_msg'])){
		//redirect if missing_msg is a url
		if(preg_match('/^http/i',$CONFIG['missing_msg'])){
			header("Location: {$CONFIG['missing_msg']}");
			exit;
        }
        else{
			$PAGE['body']=$CONFIG['missing_msg'];
		}
	}
	$_REQUEST['missing_page']=$_REQUEST['_view'];
	//display the No Page error in the main template
	$tid=2;
	if(isset($_REQUEST['_template']) && strlen($_REQUEST['_template'])){$tid=$_REQUEST['_template'];}
	elseif(isset($_SESSION['w_MINIFY']['template_id'])){$tid=$_SESSION['w_MINIFY']['template_id'];}
	elseif(isset($CONFIG['missing_template'])){$tid=$CONFIG['missing_template'];}
	if(isNum($tid)){
		$TEMPLATE=getDBRecord(array('-table'=>'_templates','-notimestamp'=>1,'_id'=>$tid));
	}
	else{
		$TEMPLATE=getDBRecord(array('-table'=>'_templates','-notimestamp'=>1,'name'=>$tid));
	}
	//set minify array
	wasqlSetMinify(0);
	if(is_array($TEMPLATE)){
		if(strlen(trim($TEMPLATE['functions']))){
			$ok=includeDBOnce(array('-table'=>'_templates','-field'=>'functions','-where'=>"_id={$TEMPLATE['_id']}"));
			if(!isNum($ok) && strlen(trim($ok))){echo $ok;}
        }
		//show the page
		$htm=$TEMPLATE['body'];
		//$htm=evalInsertPage($htm);
		$htm=evalPHP($htm);
    	$htm=str_replace('@self(body)',$PAGE['body'],$htm);
    	//$htm=evalInsertPage($htm);
    	$htm = evalPHP($htm);
    	echo trim($htm);
    	unset($htm);
    	echo $wasql_debugValueContent;
	}
	else{
		abort("No PAGE<br>\n" . printValue($_REQUEST));
	}
}
//---------- begin function indexUserAccess ----
/**
 * @author slloyd
 * @exclude  - this function is for internal use only and thus excluded from the manual
 */
function indexUserAccess(){
	global $CONFIG;
	global $PAGE;
	global $TEMPLATE;
	$TEMPLATE=null;
	if(isset($CONFIG['access_page'])){
		$pid=$CONFIG['access_page'];
		if(isNum($pid)){
			$PAGE=getDBRecord(array('-table'=>'_pages','-notimestamp'=>1,'_id'=>$pid));
		}
		else{
			$PAGE=getDBRecord(array('-table'=>'_pages','-notimestamp'=>1,'name'=>$pid));
		}
		if(!isset($CONFIG['access_template']) && isNum($PAGE['_template'])){
        	$CONFIG['access_template']=$PAGE['_template'];
		}
	}
	else{
		$PAGE=array('body'=>userLoginForm());
	}
	if(isset($CONFIG['access_template'])){
		$tid=$CONFIG['access_template'];
		if(isNum($tid)){
			$TEMPLATE=getDBRecord(array('-table'=>'_templates','-notimestamp'=>1,'_id'=>$tid));
		}
		else{
			$TEMPLATE=getDBRecord(array('-table'=>'_templates','-notimestamp'=>1,'name'=>$tid));
		}
	}
	if(is_array($TEMPLATE)){
		wasqlSetMinify();
		if(strlen(trim($TEMPLATE['functions']))){
			$ok=includeDBOnce(array('-table'=>'_templates','-field'=>'functions','-where'=>"_id={$TEMPLATE['_id']}"));
			if(!isNum($ok) && strlen(trim($ok))){echo $ok;}
        }
        //load page functions
        if(strlen(trim($PAGE['functions']))){
			$iopts=array('-table'=>'_pages','-field'=>'functions','-where'=>"_id={$PAGE['_id']}");
			$ok=includeDBOnce($iopts);
			if(!isNum($ok) && strlen(trim($ok))){echo $ok;}
        }
		$htm=$TEMPLATE['body'];
		$htm=evalPHP($htm);
    	$htm=str_replace('@self(body)',$PAGE['body'],$htm);
    	$htm = evalPHP($htm);
    	echo trim($htm);
    	unset($htm);
    	echo $wasql_debugValueContent;
    	exit;
	}
	else{
		if(!isset($CONFIG['access_title'])){
			$CONFIG['access_title']=$_SERVER['HTTP_HOST'];
		}
		if(!isset($CONFIG['access_subtitle'])){
			$CONFIG['access_subtitle']="Login required to access this site";
		}
    	abort(userLoginForm(),$CONFIG['access_title'],$CONFIG['access_subtitle']);
	}
}
