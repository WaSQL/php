<?php
$progpath=dirname(__FILE__);
include_once("{$progpath}/common.php");
include_once("{$progpath}/usertoken.php");
global $user_logfile;
$user_scriptname=basename(__FILE__, '.php');
$wpath=dirname( dirname(__FILE__) );
if(PHP_OS == 'WINNT' || PHP_OS == 'WIN32' || PHP_OS == 'Windows'){
	$user_logfile="{$wpath}\\logs\\{$user_scriptname}.log";
	$user_logfile=str_replace("/","\\",$user_logfile);
}
else{
   	$user_logfile="{$wpath}/logs/{$user_scriptname}.log";
}
//requires common,wasql, and database to be loaded first
//parse Server Variables
if(!isset($_SERVER['UNIQUE_HOST'])){parseEnv();}
if(!isDBTable('_users')){
	return;
}
global $USER;
global $CONFIG;
global $ConfigXml;
//Check for any Wasql variables in the header and add to $_REQUEST
if(function_exists('getallheaders')){
	$headers=getallheaders();
	foreach($headers as $name => $value){
		//authorization: Bearer {_authkey} support
		if(preg_match('/^Authorization$/i',$name,$m)){
			$_REQUEST['_auth']=trim(preg_replace('/^Bearer/i','',trim($value)));
		}
		elseif(preg_match('/^WaSQL[\-\_](.+?)$/i',$name,$m)){
			$k=trim(strtolower($m[1]));
			switch($k){
				case 'auth':$k='_auth';break;
				case 'noguid':$k='_noguid';break;
				case 'sessionid':$k='_sessionid';break;
			}
			$_REQUEST[$k]=$value;
			//echo "HERE:{$k} = {$_REQUEST[$k]}<br>".PHP_EOL;
		}
	}
	//echo printValue($_REQUEST);exit;
}
else{
	//PHP-FPM does not have the getallheaders but passes them through via HTTP_ in $_SERVER
	foreach($_SERVER as $name=>$value){
		//authorization: Bearer {_authkey} support
		if(preg_match('/^HTTP\_Authorization$/i',$name,$m)){
			$_REQUEST['_auth']=trim(preg_replace('/^Bearer/i','',trim($value)));
		}
		elseif(preg_match('/^HTTP\_WASQL[\-\_](.+)$/i',$name,$m)){
			$k=trim(strtolower($m[1]));
			switch($k){
				case 'auth':$k='_auth';break;
				case 'noguid':$k='_noguid';break;
				case 'sessionid':$k='_sessionid';break;
			}
			$_REQUEST[$k]=$value;
		}
	}
}
//look for logoff
if(isset($_REQUEST['_logout']) && $_REQUEST['_logout']==1 && (!isset($_REQUEST['_login']) || $_REQUEST['_login'] != 1)){
	//$_REQUEST=array();
	userLogout();
}
elseif(isset($_REQUEST['_logoff']) && $_REQUEST['_logoff']==1 && (!isset($_REQUEST['_login']) || $_REQUEST['_login'] != 1)){
	//$_REQUEST=array();
	userLogout();
}
$USER=array();
// Check for postedit write
if(
	isset($_REQUEST['_action']) && $_REQUEST['_action']=='postEdit' 
	&& isset($_REQUEST['_base64']) && $_REQUEST['_base64']==1 
	&& isset($_REQUEST['_return']) && $_REQUEST['_return']=='XML'
	&& isset($_REQUEST['_md5sha']) && strlen($_REQUEST['_md5sha'])
	&& isset($_REQUEST['_auth']) && $_REQUEST['_auth']==1 
	&& isset($_REQUEST['username']) && strlen($_REQUEST['username']) 
	&& isset($_REQUEST['apikey']) && strlen($_REQUEST['apikey'])
	){
	//apikey code
	$rec=userDecodeApikeyAuth($_REQUEST['apikey'],$_REQUEST['username']);
	//confirm record is valid and active
	if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
		$USER=$rec;
		$ok=userSetCookie($rec);
		$ok=commonLogMessage('user',"Apikey Auth passed for user {$rec['username']}");
	}
	else{
		$_REQUEST['login_failed']=1;
		$ok=commonLogMessage('user',"Apikey Auth failed for user ".($_REQUEST['username']??''));
	}
}
// Check for postedit read
elseif(
	isset($_REQUEST['apimethod']) && $_REQUEST['apimethod']=='posteditxmlfromjson' 
	&& isset($_REQUEST['encoding']) && $_REQUEST['encoding']=='base64'  
	&& isset($_REQUEST['postedittables']) && strlen($_REQUEST['postedittables']) 
	&& isset($_REQUEST['json']) && strlen($_REQUEST['json'])
	&& isset($_REQUEST['_auth']) && $_REQUEST['_auth']==1 
	&& isset($_REQUEST['username']) && strlen($_REQUEST['username']) 
	&& isset($_REQUEST['apikey']) && strlen($_REQUEST['apikey'])
	){
	//apikey code
	$rec=userDecodeApikeyAuth($_REQUEST['apikey'],$_REQUEST['username']);
	//confirm record is valid and active
	if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
		$USER=$rec;
		$ok=userSetCookie($rec);
		$ok=commonLogMessage('user',"Apikey Auth passed for user {$rec['username']}");
	}
	else{
		$_REQUEST['login_failed']=1;
		$ok=commonLogMessage('user',"Apikey Auth failed for user ".($_REQUEST['username']??''));
	}
}
// Check for Okta SSO user/session
elseif(isset($CONFIG['auth_method']) && strpos(strtolower($CONFIG['auth_method']), 'okta') !== false){
	//userOktaAuth redirects to Okta when nobody is signed in. A null here means signing in failed, or the person just logged out
	$okta_new=empty($_SESSION['okta']['user_id']);
	$rec=userOktaAuth();
	if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
		$USER=$rec;
		$ok=userSetCookie($rec);
		if($okta_new){
			$ok=commonLogMessage('user',"Okta Auth passed for user {$rec['username']}");
			if($rec['utype']==0){
				$ok=commonLogMessage('user'," -- {$rec['username']} is an admin");
			}
		}
	}
	elseif(isset($rec['_id'])){
		$_REQUEST['login_failed']=1;
		$_REQUEST['_login_error']='This account is not active.';
		$ok=commonLogMessage('user',"OKTA Auth failed: {$rec['username']} is not active");
	}
	elseif(isset($_REQUEST['_login_error'])){
		$_REQUEST['login_failed']=1;
		$ok=commonLogMessage('user',"OKTA Auth failed: ".userLogReason($_REQUEST['_login_error']));
	}
}
//check for login request via multiple ways - _auth, _tauth, ldap, user/pass
elseif(
	isset($_REQUEST['_auth']) && $_REQUEST['_auth']==1 
	&& isset($_REQUEST['username']) && strlen($_REQUEST['username']) 
	&& isset($_REQUEST['apikey']) && strlen($_REQUEST['apikey'])
	){
	//apikey code
	$rec=userDecodeApikeyAuth($_REQUEST['apikey'],$_REQUEST['username']);
	//confirm record is valid and active
	if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
		$USER=$rec;
		$ok=userSetCookie($rec);
		$ok=commonLogMessage('user',"Apikey Auth passed for user {$rec['username']}");
	}
	else{
		$_REQUEST['login_failed']=1;
		$ok=commonLogMessage('user',"Apikey Auth failed for user ".($_REQUEST['username']??''));
	}
}
elseif(isset($_REQUEST['_auth']) && is_string($_REQUEST['_auth']) && strlen($_REQUEST['_auth'])){
	//auth code
	$rec=userDecodeAuthCode($_REQUEST['_auth']);
	//confirm record is valid and active
	if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
		$USER=$rec;
		$ok=userSetCookie($rec);
		$ok=commonLogMessage('user',"Auth passed for user {$rec['username']}");
	}
	else{
		$_REQUEST['login_failed']=1;
		$ok=commonLogMessage('user',"Auth failed for user ".($_REQUEST['username']??''));
	}
}
elseif(isset($_REQUEST['_tauth']) && is_string($_REQUEST['_tauth']) && strlen($_REQUEST['_tauth'])){
	//temporary auth code
	$rec=userDecodeTempAuthCode($_REQUEST['_tauth']);
	//confirm record is valid and active
	if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
		$USER=$rec;
		$ok=userSetCookie($rec);
		$ok=commonLogMessage('user',"Temp Auth passed for user {$rec['username']}");
	}
	else{
		$_REQUEST['login_failed']=1;
		$ok=commonLogMessage('user',"Temp Auth failed for user ".($_REQUEST['username']??''));
	}
}
elseif(isset($_REQUEST['_sessionid']) && is_string($_REQUEST['_sessionid']) && strlen($_REQUEST['_sessionid'])){
	//temporary auth code
	$rec=userDecodeSessionAuthCode($_REQUEST['_sessionid']);
	//confirm record is valid and active
	if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
		$USER=$rec;
		$ok=userSetCookie($rec);
		$ok=commonLogMessage('user',"Session Auth passed for user {$rec['username']}");
	}
	else{
		$_REQUEST['login_failed']=1;
		if(isset($rec['username'])){
			$ok=commonLogMessage('user',"Session Auth failed for user {$rec['username']}");
		}
		else{
			$ok=commonLogMessage('user',"Session Auth failed");
		}

	}
}
elseif(isset($_REQUEST['_login']) && $_REQUEST['_login']==1 && isset($_REQUEST['password']) && strlen($_REQUEST['password'])){
	//login form
	if(isset($_REQUEST['username']) && strlen($_REQUEST['username'])){
		//use ldap?
		if(isset($CONFIG['authldap']) || isset($CONFIG['authldaps'])){
			//ldap auth
			$ok=commonLogMessage('user',"LDAP Auth Request from ".($_REQUEST['username']??''));
			$rec=userDecodeLDAPAuth($_REQUEST['username'],$_REQUEST['password']);
			//confirm record is valid and active
			if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
				$USER=$rec;
				$ok=userSetCookie($rec);
				$ok=commonLogMessage('user',"LDAP Auth passed for user {$rec['username']}");
				if($rec['utype']==0){
					$ok=commonLogMessage('user'," -- {$rec['username']} is an admin");
				}
			}
			else{
				$_REQUEST['login_failed']=1;
				$ok=commonLogMessage('user',"LDAP Auth failed for user ".($_REQUEST['username']??''));
			}
		}
		else{
			//username/password auth
			$rec=userDecodeUsernameAuth($_REQUEST['username'],$_REQUEST['password']);
			//confirm record is valid and active
			 if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
				$USER=$rec;
				$ok=userSetCookie($rec);
				$ok=commonLogMessage('user',"Username Auth passed for user {$rec['username']}");
			}
			else{
				$_REQUEST['login_failed']=1;
				if(isset($rec['username'])){
					$ok=commonLogMessage('user',"Username Auth failed for user {$rec['username']}");
				}
				else{
					$ok=commonLogMessage('user',"Username Auth failed");
				}
			}
		}
	}
	elseif(isset($_REQUEST['email']) && strlen($_REQUEST['email'])){
		//email/password auth
		$rec=userDecodeEmailAuth($_REQUEST['email'],$_REQUEST['password']);
		//confirm record is valid and active
		 if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
			$USER=$rec;
			$ok=userSetCookie($rec);
			$ok=commonLogMessage('user',"Email Auth passed for user {$rec['username']}");
		}
		else{
			$_REQUEST['login_failed']=1;
			if(isset($rec['username'])){
				$ok=commonLogMessage('user',"Email Auth failed for user {$rec['username']}");
			}
			else{
				$ok=commonLogMessage('user',"Email Auth failed");
			}
		}
	}
	elseif(isset($_REQUEST['phone']) && strlen($_REQUEST['phone'])){
		//phone/password auth
		$rec=userDecodePhoneAuth($_REQUEST['phone'],$_REQUEST['password']);
		//confirm record is valid and active
		 if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
			$USER=$rec;
			$ok=userSetCookie($rec);
			$ok=commonLogMessage('user',"Phone Auth passed for user {$rec['username']}");
		}
		else{
			$_REQUEST['login_failed']=1;
			if(isset($rec['username'])){
				$ok=commonLogMessage('user',"Phone Auth failed for user {$rec['username']}");
			}
			else{
				$ok=commonLogMessage('user',"Phone Auth failed");
			}
		}
	}
}
elseif(isset($_COOKIE['WASQLGUID'])){
	$rec=userDecodeCookieCode($_COOKIE['WASQLGUID']);
	//confirm record is valid and active
	 if(isset($rec['_id']) && (!isset($rec['active']) || $rec['active']==1)){
		$USER=$rec;
		$ok=userSetCookie($rec);
	}
	else{
		if(substr_count((string)$_COOKIE['WASQLGUID'],'.')==2){$_REQUEST['login_failed']=1;}
		commonSetCookie('WASQLGUID', null, -1, '/');
	}
}
global $SETTINGS;
if(isset($USER['_id'])){
	if(!isDBTable('_settings')){$ok=createWasqlTable('_settings');}
	$uid=isset($USER['_id'])?$USER['_id']:0;
	$SETTINGS=settingsValues($uid);
}




/**
* @exclude  - this function is for internal use only- excluded from docs
*/
function userGetApikey($rec=array()){
	return userTokenCreate($rec,'apikey');
}
/**
* @exclude  - this function is for internal use only- excluded from docs
*/
function userDecodeApikeyAuth($apikey,$user){
	$rec=userTokenUser($apikey,'apikey');
	//the key has to belong to the user named beside it
	if(!isset($rec['_id']) || !is_string($user) || strcasecmp($rec['username'],$user) != 0){return null;}
	return $rec;
}
/**
* @exclude  - this function is for internal use only- excluded from docs
*/
function userGetAuthCode($rec=array()){
	return userTokenCreate($rec,'auth');
}
/**
* @exclude  - this function is for internal use only- excluded from docs
*/
function userDecodeAuthCode($authcode){
	return userTokenUser($authcode,'auth');
}
/**
* @exclude  - this function is for internal use only- excluded from docs
*/
function userGetTempAuthCode($rec=array()){
	return userTokenCreate($rec,'tauth',userGetTempAuthLinkTimout()*60);
}
/**
* @exclude  - this function is for internal use only- excluded from docs
*/
function userDecodeTempAuthCode($authcode){
	return userTokenUser($authcode,'tauth');
}
//---------- begin function userGetTempAuthLink ----
/**
* get a temporary auth link that you can email to a user.
* @return string
* @usage
*	global $USER;
*	$temp_auth_link=userGetTempAuthLink($USER);
*	$auth_link_timeout=userGetTempAuthLinkTimout();
*/
function userGetTempAuthLink($rec=array(),$pagename=''){
	global $USER;
	if(!is_array($rec) && isNum($rec)){
		if($rec==0 || $rec == $USER['_id']){
			$rec=$USER;
		}
		else{
			$rec=getDBRecordById('_users',$rec);
		}
	}
	if(!isset($rec['_id']) || !isNum($rec['_id'])){return null;}
	//make sure pagename starts with a slash
	if(strlen($pagename) && !preg_match('/^\//',$pagename)){
		$pagename="/".$pagename;
	}
	$tauth=userGetTempAuthCode($rec);
	$http=isSSL()?'https://':'http://';
	$href=$http.$_SERVER['HTTP_HOST'].$pagename.'?_tauth='.$tauth;
	return $href;
}
//---------- begin function userGetTempAuthCode ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userGetSessionAuthCode($rec=array()){
	global $CONFIG;
	$minutes=isset($CONFIG['session_timeout'])?(int)$CONFIG['session_timeout']:0;
	return userTokenCreate($rec,'session',($minutes > 0?$minutes:10)*60);
}
//---------- begin function userDecodeTempAuthCode ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userDecodeSessionAuthCode($authcode){
	return userTokenUser($authcode,'session');
}
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userOktaAuth(){
	global $CONFIG;
	// Instantiate the Okta class
	loadExtras('okta');
	$params=array(
		'auth_method'         => $CONFIG['okta_auth_method'] ?? null,
		'client_id'           => $CONFIG['okta_client_id'] ?? null,
		'client_secret'       => $CONFIG['okta_client_secret'] ?? null,
		'metadata_url'        => $CONFIG['okta_metadata_url'] ?? null,
		'redirect_uri'        => $CONFIG['okta_redirect_uri'] ?? null,
		'restrict_auto_login_duration' => 15 // Seconds
	);
	try{
		$okta=Okta::getInstance($params, true);
	}
	catch(Throwable $e) {
		debugValue($e->getMessage());
		$_REQUEST['_login_error']=encodeHtml($e->getMessage());
		return null;
	}
	$okta_username=$okta->getAuthenticatedUsername();
	if(!strlen($okta_username)){return null;}
	//already matched to a user record during this session
	if(isset($_SESSION['okta']['user_id'])){
		$rec=getDBRecord(array('-table'=>'_users','-relate'=>1,'-where'=>'_id='.(int)$_SESSION['okta']['user_id']));
		if(isset($rec['_id'])){return $rec;}
		unset($_SESSION['okta']['user_id']);
	}
	//Okta names some fields differently than _users does
	$profile=array_change_key_case((array)$_SESSION['okta']['profile']);
	$verified=!isset($profile['email_verified']) || in_array($profile['email_verified'],array(true,1,'1','true'),true);
	foreach(array('given_name'=>'firstname','family_name'=>'lastname','phone_number'=>'phone') as $from=>$to){
		if(isset($profile[$from]) && !isset($profile[$to])){$profile[$to]=$profile[$from];}
	}
	$profile['username']=$okta_username;
	// If also using LDAP, get and merge LDAP profile array with Okta profile array. The LDAP values win, username included
	if(strpos(strtolower($CONFIG['auth_method']),'ldap')!==false){
		$ldaprec=userOktaLDAPRecord($okta_username);
		//disabled in LDAP
		if(isset($ldaprec['active']) && !$ldaprec['active']){
			$_REQUEST['_login_error']='This account is not active.';
			return null;
		}
		foreach($ldaprec as $k=>$v){$profile[$k]=$v;}
		if(isset($ldaprec['email'])){$verified=true;}
	}
	$rec=userOktaSaveUser($profile,$verified);
	if(isset($rec['_id'])){
		$_SESSION['okta']['user_id']=$rec['_id'];
		return $rec;
	}
	return null;
}
//---------- begin function userOktaLDAPRecord ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe looks a person who signed in with Okta up in LDAP, using the service account in the config
* @param username string - their Okta username, matched against mail and samaccountname
* @return array - the LDAP record, or an empty array
*/
function userOktaLDAPRecord($username){
	global $CONFIG;
	global $ldapInfo;
	if(!isset($CONFIG['authldap']) || !isset($CONFIG['authldap_username']) || !isset($CONFIG['authldap_password'])){return array();}
	loadExtras('ldap');
	$authopts=array(
		'-host'		=> $CONFIG['authldap'],
		'-username'	=> $CONFIG['authldap_username'],
		'-password'	=> $CONFIG['authldap_password'],
	);
	foreach(array('domain','secure','checkmemberof') as $k){
		if(isset($CONFIG["authldap_{$k}"])){$authopts["-{$k}"]=$CONFIG["authldap_{$k}"];}
	}
	$auth=ldapAuth($authopts);
	if(!is_array($auth)){
		$ok=commonLogMessage('user',"userOktaAuth LDAP lookup failed for {$username}: ".userLogReason($auth));
		return array();
	}
	if(isset($CONFIG['authldap_basedn']) && strlen($CONFIG['authldap_basedn'])){
		$ldapInfo['basedn']=$CONFIG['authldap_basedn'];
	}
	$name=ldap_escape($username,'',LDAP_ESCAPE_FILTER);
	$recs=ldapSearch("(|(mail={$name})(samaccountname={$name}))",'samaccountname,mail','*');
	return isset($recs[0]) && is_array($recs[0])?$recs[0]:array();
}
//---------- begin function userOktaSaveUser ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe finds the _users record for an Okta profile and updates it, or adds one.
*	Matches on username first, then on email when exactly one user has it. Never changes the password, active flag
*	or username of an existing user, and only ever raises utype to admin (authldap_admin), so admins set in WaSQL stay admins.
* @param profile array - field=>value, username required
* @param email_verified boolean - false means the email can't be used to find an existing user
* @return array - the user record, or null with $_REQUEST['_login_error'] set
*/
function userOktaSaveUser($profile,$email_verified=true){
	global $CONFIG;
	$username=trim((string)$profile['username']);
	$email=isset($profile['email']) && is_string($profile['email'])?trim($profile['email']):'';
	$rec=getDBRecord(array('-table'=>'_users','-where'=>"username='".databaseEscapeString($username)."'"));
	if(!isset($rec['_id']) && strlen($email) && $email_verified){
		$recs=getDBRecords(array('-table'=>'_users','-where'=>"email='".databaseEscapeString($email)."'",'-limit'=>2));
		if(is_array($recs) && count($recs)==1){$rec=reset($recs);}
	}
	$finfo=getDBFieldInfo('_users');
	$opts=array();
	foreach($finfo as $field=>$info){
		if(!isset($profile[$field]) || stringBeginsWith($field,'_') || in_array($field,array('username','password','active','utype'))){continue;}
		$val=$profile[$field];
		if($info['_dbtype']=='json'){
			if(is_array($val)){$val=json_encode($val);}
			elseif(in_array(strtolower($field),array('memberof_cn','memberof_ou','distinguishedname_ou','objectcategory','objectclass'))){
				$val=json_encode(preg_split('/\,/',(string)$val));
			}
		}
		elseif(is_array($val)){continue;}
		elseif(is_bool($val)){$val=$val?1:0;}
		$opts[$field]=$val;
	}
	$admins=isset($CONFIG['authldap_admin'])?array_map('trim',preg_split('/[\,\;\:]+/',$CONFIG['authldap_admin'])):array();
	$is_admin=in_array($username,$admins,true);
	$opts['-table']='_users';
	if(isset($rec['_id'])){
		$id=$rec['_id'];
		if($is_admin){$opts['utype']=0;}
		$opts['-where']="_id={$id}";
		//a blocked account is left alone, and php/user.php turns it away
		$ok=(isset($rec['active']) && $rec['active']!=1) || count($opts)==2?1:editDBRecord($opts);
	}
	else{
		$opts['username']=$username;
		$opts['utype']=$is_admin?0:1;
		//nobody knows this password. It only keeps the account from having a blank one
		$opts['password']=userEncryptPW(bin2hex(random_bytes(16)));
		$id=$ok=addDBRecord($opts);
	}
	if(!isNum($ok)){
		$ok=commonLogMessage('user',"userOktaAuth could not save user {$username}: ".userLogReason($ok));
		$_REQUEST['_login_error']='Your user record could not be saved.';
		return null;
	}
	return getDBRecord(array('-table'=>'_users','-relate'=>1,'-where'=>"_id={$id}"));
}

//---------- begin function userDecodeLDAPAuth ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userDecodeLDAPAuth($user,$pass){
	global $CONFIG;
	loadExtras('ldap');
 	//authldaps is the secure (ldaps://) form of authldap
 	$secure=0;
 	if(isset($CONFIG['authldap']) && strlen($CONFIG['authldap'])){
 		$host=$CONFIG['authldap'];
 	}
 	elseif(isset($CONFIG['authldaps']) && strlen($CONFIG['authldaps'])){
 		$host=$CONFIG['authldaps'];
 		$secure=1;
 	}
 	else{
 		$host='';
 	}
 	if(!empty($CONFIG['authldap_secure'])){$secure=1;}
 	if(!strlen($host)){
 		$ok=commonLogMessage('user',"userDecodeLDAPAuth Failed -no host. user {$user}");
 		$_REQUEST['_login_error']="userDecodeLDAPAuth Failed -no host";
 		return null;
 	}
 	$ok=commonLogMessage('user',"userDecodeLDAPAuth calling host - {$host}");
 	$authopts=array(
		'-host'		=> $host,
		'-username'	=> $user,
		'-password'	=> $pass
	);
	if(isset($CONFIG['authldap_domain'])){
    	$authopts['-domain']=$CONFIG['authldap_domain'];
	}
	if($secure){
    	$authopts['-secure']=1;
	}
	if(isset($CONFIG['authldap_checkmemberof'])){
    	$authopts['-checkmemberof']=$CONFIG['authldap_checkmemberof'];
	}
 	$ldap=ldapAuth($authopts);
 	//confirm valid ldap record
 	if(!isset($ldap['username'])){
 		$ok=commonLogMessage('user',"userDecodeLDAPAuth ldapAuth Failed for {$user}: ".userLogReason($ldap));
 		$_REQUEST['_login_error']="userDecodeLDAPAuth ldapAuth Failed";
 		return null;
 	}
   	$finfo=getDBFieldInfo('_users');
   	$addopts=array();
   	//convert some fields to JSON if the field type is json
   	$upserts=array('utype');
   	foreach($finfo as $field=>$info){
   		if(!isset($ldap[$field])){continue;}
   		if($field != 'username' && !stringBeginsWith($field,'_')){$upserts[]=$field;}
   		if($info['_dbtype']=='json'){
        	switch(strtolower($field)){
        		case 'memberof_cn':
        		case 'memberof_ou':
        		case 'distinguishedname_ou':
        		case 'objectcategory':
        		case 'objectclass':
        			$addopts[$field]=json_encode(preg_split('/\,/',$ldap[$field]));
        		break;
        		default:
        			$addopts[$field]=$ldap[$field];
        		break;
        	}
        }
        else{
        	switch($field){
        		case 'password':
        			$addopts[$field]=userEncryptPW($ldap['password']);
        		break;
        		default:
        			$addopts[$field]=$ldap[$field];
        		break;
        	}
        }
    }
    $addopts['utype']=1;
    if(isset($CONFIG['authldap_admin'])){
       	$admins=preg_split('/[\,\;\:]+/',$CONFIG['authldap_admin']);
       	if(in_array($ldap['username'],$admins)){
       		$addopts['utype']=0;
       	}
	}
  	//add or update this user record
  	$addopts['-upsert']=implode(',',$upserts);
  	$addopts['-table']='_users';
  	$ok=addDBRecord($addopts);
  	if(!isNum($ok)){
  		$ok=commonLogMessage('user',"userDecodeLDAPAuth addDBRecord Failed for {$ldap['username']}: ".userLogReason($ok));
  	}
  	else{
  		$ok=commonLogMessage('user',"userDecodeLDAPAuth passed for {$ldap['username']}. Fields updated: {$addopts['-upsert']}");
  	}
  	//only match on email when the LDAP record has one - an empty email would match any other user with a blank email
  	$ldap_email=isset($ldap['email'])?$ldap['email']:'';
  	$ldap_where="username='{$ldap['username']}'";
  	if(strlen($ldap_email)){$ldap_where.=" or email='{$ldap_email}'";}
  	$rec=getDBRecord(array('-table'=>'_users','-relate'=>1,'-where'=>$ldap_where));
  	if(isset($rec['_id'])){
  		//$ok=commonLogMessage('user',"userDecodeLDAPAuth Passed for {$rec['username']}");
  		return $rec;
  	}
  	else{
  		//$ok=commonLogMessage('user',"userDecodeLDAPAuth Failed for {$user}");
  		$_REQUEST['_login_error']="userDecodeLDAPAuth Failed";
  		return null;
  	}
}
//---------- begin function userDecodeUsernameAuth ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userDecodeUsernameAuth($user,$pass){
	global $CONFIG;
	$rec=getDBRecord(array('-table'=>'_users','-relate'=>1,'username'=>addslashes($user)));
	//optional: allow an email address to be entered in the username field (config.xml: login_allow_email=1)
	if(!isset($rec['_id']) && !empty($CONFIG['login_allow_email']) && isEmail($user)){
		$rec=getDBRecord(array('-table'=>'_users','-relate'=>1,'email'=>addslashes($user)));
	}
	if(!isset($rec['_id'])){
		//$ok=commonLogMessage('user',"userDecodeUsernameAuth Failed - no rec for user {$user}");
		$_REQUEST['_login_error']="userDecodeUsernameAuth Failed - no rec";
		return null;
	}
	if(userIsEncryptedPW($rec['password'])){
		$pw=userEncryptPW(addslashes($pass));
		if($pw != $rec['password']){
			//$ok=commonLogMessage('user',"userDecodeUsernameAuth Failed - password failed for user {$user}");
			$_REQUEST['_login_error']="userDecodeUsernameAuth Failed - pw";
			return null;
		}
	}
	else{
		if($pass != $rec['password']){
			//$ok=commonLogMessage('user',"userDecodeUsernameAuth Failed - password2 failed for user {$user}");
			$_REQUEST['_login_error']="userDecodeUsernameAuth Failed - pw2";
			return null;
		}
	}
	return $rec;
}
//---------- begin function userDecodeEmailAuth ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userDecodeEmailAuth($email,$pass){
	$rec=getDBRecord(array('-table'=>'_users','-relate'=>1,'email'=>addslashes($email)));
	if(!isset($rec['_id'])){
		//$ok=commonLogMessage('user',"userDecodeEmailAuth Failed - no rec for email {$email}");
		$_REQUEST['_login_error']="userDecodeEmailAuth Failed - no rec";
		return null;
	}
	if(userIsEncryptedPW($rec['password'])){
		$pw=userEncryptPW(addslashes($pass));
		if($pw != $rec['password']){
			//$ok=commonLogMessage('user',"userDecodeEmailAuth Failed - password failed for email {$email}");
			$_REQUEST['_login_error']="userDecodeEmailAuth Failed - pw";
			return null;
		}
	}
	else{
		if($pass != $rec['password']){
			//$ok=commonLogMessage('user',"userDecodeEmailAuth Failed - password failed for email {$email}");
			$_REQUEST['_login_error']="userDecodeEmailAuth Failed - pw2";
			return null;
		}
	}
	return $rec;
}
//---------- begin function userDecodeEmailAuth ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userDecodePhoneAuth($phone,$pass){
	$rec=getDBRecord(array('-table'=>'_users','-relate'=>1,'phone'=>addslashes($phone)));
	if(!isset($rec['_id'])){
		$_REQUEST['_login_error']="Invalid Account";
		//$ok=commonLogMessage('user',"userDecodePhoneAuth Failed - no rec for phone {$phone}");
		return null;
	}
	if(userIsEncryptedPW($rec['password'])){
		$pw=userEncryptPW(addslashes($pass));
		if($pw != $rec['password']){
			$_REQUEST['_login_error']="Phone Auth Check 1 Failed";
			//$ok=commonLogMessage('user',"userDecodePhoneAuth Failed - password failed for phone {$phone}");
			return null;
		}
	}
	else{
		if($pass != $rec['password']){
			$_REQUEST['_login_error']="Phone Auth Check 2 Failed".printValue($rec);
			//$ok=commonLogMessage('user',"userDecodePhoneAuth Failed - password failed for phone {$phone}");
			return null;
		}
	}
	return $rec;
}
//---------- begin function userGetTempAuthLinkTimout ----
/**
* gets the number of minutes a temporary auth link is valid for. Set by auth_timeout in config.xml.
* @return number
* @usage
*	global $USER;
*	$temp_auth_link=userGetTempAuthLink($USER);
*	$auth_link_timeout=userGetTempAuthLinkTimout();
*/
function userGetTempAuthLinkTimout(){
	global $CONFIG;
	$minutes=isset($CONFIG['auth_timeout'])?$CONFIG['auth_timeout']:30;
	return $minutes;
}
/**
* @exclude  - this function is for internal use only- excluded from docs
*/
function userGetTimeout($type,$rec=array()){
	switch(strtolower($type)){
		case 'auth':
		case 'auth_timeout':
			if(isset($rec['auth_timeout']) && strlen($rec['auth_timeout'])){
				$timeout=$rec['auth_timeout'];
			}
			elseif(isset($CONFIG['auth_timeout']) && strlen($CONFIG['auth_timeout'])){
				$timeout=$CONFIG['auth_timeout'];
			}
			else{
				$timeout='1 year';
			}
		break;
		case 'tauth':
		case 'tauth_timeout':
			if(isset($rec['tauth_timeout']) && strlen($rec['tauth_timeout'])){
				$timeout=$rec['tauth_timeout'];
			}
			elseif(isset($CONFIG['tauth_timeout']) && strlen($CONFIG['tauth_timeout'])){
				$timeout=$CONFIG['tauth_timeout'];
			}
			else{
				$timeout='30 min';
			}
		break;
		case 'sessionid':
		case 'sessionid_timeout':
			if(isset($rec['sessionid_timeout']) && strlen($rec['sessionid_timeout'])){
				$timeout=$rec['sessionid_timeout'];
			}
			elseif(isset($CONFIG['sessionid_timeout']) && strlen($CONFIG['sessionid_timeout'])){
				$timeout=$CONFIG['sessionid_timeout'];
			}
			else{
				$timeout='10 min';
			}
		break;
		case 'apikey':
		case 'apikey_timeout':
			if(isset($rec['apikey_timeout']) && strlen($rec['apikey_timeout'])){
				$timeout=$rec['apikey_timeout'];
			}
			elseif(isset($CONFIG['apikey_timeout']) && strlen($CONFIG['apikey_timeout'])){
				$timeout=$CONFIG['apikey_timeout'];
			}
			else{
				$timeout='1 year';
			}
		break;
		case 'ldap':
		case 'ldap_timeout':
			if(isset($rec['ldap_timeout']) && strlen($rec['ldap_timeout'])){
				$timeout=$rec['ldap_timeout'];
			}
			elseif(isset($CONFIG['ldap_timeout']) && strlen($CONFIG['ldap_timeout'])){
				$timeout=$CONFIG['ldap_timeout'];
			}
			else{
				$timeout='1 year';
			}
		break;
		default:
			$timeout='1 year';
		break;
	}
	$parts=preg_split('/\ /',$timeout,2);
	if(count($parts)==2){
		switch(strtolower(trim($parts[1]))){
			case 'year':
			case 'years':
				$days=(int)$parts[0]*365;
				$seconds=$days*86400;
			break;
			case 'month':
			case 'months':
				$days=(int)$parts[0]*30;
				$seconds=$days*86400;
			break;
			case 'day':
			case 'days':
				$days=(int)$parts[0];
				$seconds=$days*86400;
			break;
			case 'hour':
			case 'hours':
				$hours=(int)$parts[0];
				$seconds=$hours*3600;
			break;
			case 'minute':
			case 'minutes':
				$minutes=(int)$parts[0];
				$seconds=$minutes*60;
			break;
			default:
				$days=365;
				$seconds=$days*86400;
			break;
		}
	}
	return $seconds;
}
//---------- begin function userGetTempAuthCode ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userGetCookieCode($rec=array()){
	global $USER;
	global $CONFIG;
	if(!is_array($rec) && isNum($rec)){
		if($rec==0 || $rec == $USER['_id']){$rec=$USER;}
		else{$rec=getDBRecordById('_users',$rec);}
	}
	if(!isset($rec['_id']) || !isNum($rec['_id'])){return null;}
	//login_timeout on the user or in config.xml, else one year. Each request renews it.
	$timeout=isset($rec['login_timeout']) && strlen($rec['login_timeout'])?$rec['login_timeout']:(isset($CONFIG['login_timeout'])?$CONFIG['login_timeout']:'');
	return userTokenCreate($rec,'cookie',userTokenSeconds($timeout,31536000));
}
//---------- begin function userDecodeTempAuthCode ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userDecodeCookieCode($code){
	return userTokenUser($code,'cookie');
}
//---------- begin function userDecodeTempAuthCode ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userSetCookie($rec=array()){
	global $USER;
	if(!is_array($rec) && isNum($rec)){
		if($rec==0 || $rec == $USER['_id']){
			$rec=$USER;
		}
		else{
			$rec=getDBRecordById('_users',$rec);
		}
	}
	if(!isset($rec['_id']) || !isNum($rec['_id'])){return null;}
	//remove old cookies
	if(isset($_COOKIE['GUID'])){
		commonSetCookie('GUID', null, -1, '/');
	}
	if(isset($_COOKIE['WASQLRP'])){
		commonSetCookie('WASQLRP', null, -1, '/');
	}
	if(isset($_COOKIE['WASQL_ERROR'])){
		commonSetCookie('WASQL_ERROR', null, -1, '/');
	}
	$code=userGetCookieCode($rec);
	commonSetCookie("WASQLGUID", $code);
	$_SERVER['WASQLGUID']=$code;
	$USER=userSetUserInfo($rec);
	//echo $code.printValue($USER);exit;
	//look for login trigger
	if(function_exists("_usersLogin") && isUser()){
    	$ok=call_user_func("_usersLogin",$USER);
	}
	return $code;
}
//---------- begin function userSetUserInfo ----
/**
* Updates the User information
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userSetUserInfo($rec=array()){
	global $USER;
	if(!is_array($rec) && isNum($rec)){
		if($rec==0 || $rec == $USER['_id']){
			$rec=$USER;
		}
		else{
			$rec=getDBRecordById('_users',$rec);
		}
	}
	if(!isset($rec['_id']) || !isNum($rec['_id'])){return 'No ID';}
	$changes=array();
	/* update access date */
	$changes['_adate']=$rec['_adate']='NOW()';
	$finfo=getDBFieldInfo("_users");
	if(!isset($finfo['_sid'])){
		$query="ALTER TABLE _users ADD _sid varchar(150) NULL;";
		$ok=executeSQL($query);
    }
	$changes['_sid']=$rec['_sid']=$rec['_sessionid']=session_id();

	// if($finfo['password']['_dblength'] != 255 && $finfo['password']['_dbtype'] != 'text'){
	// 	//increase password length
	// 	//$ok=@databaseQuery('alter table _users modify password VARCHAR(255)');
	// }
	if(!userIsEncryptedPW($USER['password'])){
		$changes['password']=$rec['password']=userEncryptPW($USER['password']);
	}
	if(isset($finfo['_aip'])){
		$changes['_aip']=$rec['_aip']=$_SERVER['REMOTE_ADDR'];
	}
	//check for fields that match a SERVER Variable
	foreach($_SERVER as $k=>$v){
		$lk=strtolower($k);
		if(isset($finfo[$lk]) && !isset($opts[$lk]) && !is_array($v)){
			$changes[$lk]=$rec[$lk]=$v;
		}
	}
	//update the user record
	if(count($changes)){
		$ok=editDBRecordById('_users',$rec['_id'],$changes);
	}
	//_auth
	$rec['apikey']=userGetApikey($rec);
	$rec['_auth']=userGetAuthCode($rec);
	$rec['_tauth']=userGetTempAuthCode($rec);
	$rec['_sessionid']=userGetSessionAuthCode($rec);
    /* replace the user password with stars */
	//$USER['password']=preg_replace('/./','*',$USER['password']);
	ksort($rec);
	return $rec;
}

/**
* @exclude  - this function is for internal use only- excluded from docs
*/
function userSetWaSQLGUID(){
	global $USER;
	global $CONFIG;
	if(isset($_COOKIE['GUID'])){
		commonSetCookie('GUID', null, -1, '/');
	}
	if(isset($_COOKIE['WASQLRP'])){
		commonSetCookie('WASQLRP', null, -1, '/');
	}
	if(isset($_COOKIE['WASQL_ERROR'])){
		commonSetCookie('WASQL_ERROR', null, -1, '/');
	}
	if(!isset($USER['_id']) || !isNum($USER['_id'])){return false;}
	$rec=getDBRecord(array('-table'=>'_users','_id'=>$USER['_id'],'-fields'=>'_id,username,password'));
	if(!isset($rec['_id'])){
    	commonSetCookie("WASQL_ERROR", "USER");
    	return false;
    }
	$guid=userEncryptGUID($rec['_id'],$rec['username'],$rec['password']);
	commonSetCookie("WASQLGUID", $guid);
	$_SERVER['WASQLGUID']=$guid;
	setUserInfo();
	return $guid;
}
/**
* @exclude  - this function is for internal use only- excluded from docs
*/
function userAuthorizeWASQLGUID(){
	if(!isset($_COOKIE['WASQLGUID']) || !strlen($_COOKIE['WASQLGUID'])){
		return false;
	}
	$guid=urldecode($_COOKIE['WASQLGUID']);
    if(preg_match('/^([0-9]+)/',base64_decode($guid),$m)){
    	$opts=array('-table'=>'_users','_id'=>$m[1],'-relate'=>1);
    	$rec=getDBRecord($opts);
    }
    if(!isset($rec['_id'])){
    	commonSetCookie("WASQL_ERROR", "REC");
    	return false;
    }
    $checkguid=userEncryptGUID($rec['_id'],$rec['username'],$rec['password']);
    if($checkguid === $guid){
    	$_SERVER['WASQLGUID']=$guid;
    	return $rec;
    }
    commonSetCookie("WASQL_ERROR", $checkguid);
    return false;
}
//---------- begin function userEncryptPW ----
/**
* returns a secure encrypted password using WaSQL's security algorythm.
* @return string
* @param string $pw - password to be encrypted
* @usage
* 	$securePassword = userEncryptPW($originalPassword);
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
* @history - bbarten 2014-01-02 added documentation
*/
function userEncryptPW($pw){
	$salt=userEncryptSalt();
	$pw_enc=encrypt($pw,$salt);
	$pw_enc='~!'.$pw_enc.'^-';
	return $pw_enc;
}
//---------- begin function userEncryptGUID ----
/**
* returns a secure encrypted password using WaSQL's security algorythm.
* @return string
* @param string $pw - password to be encrypted
* @usage
* 	$securePassword = userEncryptPW($originalPassword);
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
* @history - bbarten 2014-01-02 added documentation
*/
function userEncryptGUID($i,$u,$p){
	$u=strrev(base64_encode($u));
	$u=preg_replace('/[\=\+\ ]+/','',$u);
	$p=strrev(base64_encode($p));
	$p=preg_replace('/[\=\+\ ]+/','',$p);
	$str=strrev(base64_encode("{$u}{$p}"));
	$str=preg_replace('/[\=\+\ ]+/','',$str);
	$str=base64_encode("{$i}l02".$str);
	$str=preg_replace('/[\=\+\ ]+/','',$str);
	return $str;
}
//---------- begin function userEncryptPassEnc ----
/**
* returns a secure encrypted password using WaSQL's security algorythm.
* @return string
* @param string $pw - password to be encrypted
* @usage
* 	$securePassword = userEncryptPW($originalPassword);
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
* @history - bbarten 2014-01-02 added documentation
*/
function userEncryptPassEnc($p){
	$salt='1A2K66RX94lobdRBRNzp3WBS9RQDzrIRXvIrtxmmmHXysj8cfJQVx89dyR8AaOrurFcjpxjN3BJabcCh0VNbtnHB3vMxUUOyEsf5G39A02-2y2fXyonJJnRGGucl5';
	return base64_encode(crypt($p,$salt));
}

//**********************************************************************************************************************//

//---------- begin function userDecryptPW ----
/**
* returns the original password that was put in and secured by WaSQL's security algorythm.
* @return string
* @param string $pw_enc - encrypted password needing to be decrypted
* @usage
*	$originalPassword = userDecryptPW($securePassword);
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
* @history - bbarten 2014-01-02 added documentation
*/
function userDecryptPW($pw_enc){
	$pw_enc=preg_replace('/^\~\!/','',$pw_enc);
	$pw_enc=preg_replace('/\^\-$/','',$pw_enc);
	$salt=userEncryptSalt();
	return decrypt($pw_enc,$salt);
}

//---------- begin function userEncryptPW ----
/**
* returns a base salt component for encrypting wasql passwords.
*         - There shouldn't be any need to use for default WaSQL functionality as unserEncryptPW will add salt.
* @return string
* @usage $pw_enc = encrypt($pw, $salt);
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
* @history
*        - bbarten 2014-01-02 added documentation
*/
function userEncryptSalt(){return 'W8SQLU53RPa55';}

//---------- begin function userIsEncryptedPW ----
/**
* returns whether a string is a WaSQL encrypted password
* @return boolean
* @param string $pw - string to be tested
* @usage
* 	if(userIsEncryptedPW($pw)){
*		$pw = userDecryptPW($pw);
*	}
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
* @history - bbarten 2014-01-02 added documentation
*/
function userIsEncryptedPW($pw=''){
	if(preg_match('/^\~\!/',$pw) && preg_match('/\^\-$/',$pw)){return true;}
	return false;
}
//---------- begin function userLoginAs ----
/**
* @describe login as another user - must be admin
* @param str - user id or username of the user to login as
* @return boolean
* @usage
*	$ok=userLoginAs(11);
*	$ok=userLoginAs('sammy');
* @author slloyd
*/
function userLoginAs($id=0){
	if(!isAdmin()){return false;}
	if(!strlen($id) || $id==0){return false;}
	if(isNum($id) && $id != 0){
		$rec=getDBRecordById('_users',$id);
	}
	else{
		$rec=getDBRecord(array(
			'-table'=>'_users',
			'username'=>$id
		));
	}
	if(!isset($rec['_id'])){return false;}
	global $USER;
	$USER=$rec;
    userSetWaSQLGUID();
    return true;
}
//---------- begin function setUserInfo ----
/**
* Updates the User information in the database  with informationn for the current user.
* @return boolean|void
* @param string $guid - not used
* @usage
*	if(setUserInfo()) === false){return 'Error: User Info was not updated';};
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
* @history - bbarten 2014-01-02 updated documentation
*/
function setUserInfo(){
	global $USER;
	if(!isUser()){return false;}
	//set WaSQL_PWE
	/* update access date */
	$adate=date("Y-m-d H:i:s");
	$finfo=getDBFieldInfo("_users");
	if(!isset($finfo['_sid'])){
		$query="ALTER TABLE _users ADD _sid varchar(150) NULL;";
		$ok=executeSQL($query);
    }
	$sessionID=session_id();
	$opts=array('-table'=>'_users','-where'=>"_id={$USER['_id']}",'_adate'=>$adate,'_sid'=>$sessionID);

	if($finfo['password']['_dblength'] != 255 && $finfo['password']['_dbtype'] != 'text'){
		//increase password length
		$ok=@databaseQuery('alter table _users modify password VARCHAR(255)');
	}
	if(!userIsEncryptedPW($USER['password'])){
		$opts['password']=userEncryptPW($USER['password']);
	}
	if(isset($finfo['_aip'])){
		$opts['_aip']=$_SERVER['REMOTE_ADDR'];
		$USER['_aip']=$_SERVER['REMOTE_ADDR'];
	}
	//check for fields that match a SERVER Variable
	foreach($_SERVER as $k=>$v){
		$lk=strtolower($k);
		if(isset($finfo[$lk]) && !isset($opts[$lk]) && !is_array($v)){
			$opts[$lk]=$v;
			$USER[$lk]=$v;
		}
	}
	//_auth
	$USER['apikey']=encodeUserAuthCode();
	$auth=encrypt("{$USER['username']}:{$USER['apikey']}",$USER['_id']);
	$USER['_auth']="{$USER['_id']}.{$auth}";
	//_sessionid
	$rtime=time();
	$rnum=rand(1,9);
	$salt="Session{$USER['_id']}{$rnum}tlaS";
	//to make the session  as secure as possible
	if(isEven($rnum)){
		$string="{$USER['username']}:{$rtime}:{$USER['apikey']}";
	}
	else{
		$string="{$rtime}:{$USER['username']}:{$USER['apikey']}";
	}
	$auth=encrypt($string,$salt);
	$USER['_sessionid']=base64_encode("{$USER['_id']}{$rnum}.{$auth}");
	$USER['_adate']=$adate;
    /* replace the user password with stars */
	//$USER['password']=preg_replace('/./','*',$USER['password']);
	ksort($USER);
	/* logout? */
	if(isset($_REQUEST['_logout']) && $_REQUEST['_logout']==1 && (!isset($_REQUEST['_login']) || $_REQUEST['_login'] != 1)){
		userLogout();
	}
	else{
		$ok=editDBRecord($opts);
	}
}

//---------- begin function userLogReason ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe turns a failure result (string or array) into a one-line reason for the user log: drops HTML,
*	the printValue() dump of the LDAP bind params (which leaked the password length) and any SQL
*	statement (which leaked the password hash), and caps the length
* @param val mixed - error string or array
* @return string
* @usage $ok=commonLogMessage('user',"userDecodeLDAPAuth addDBRecord Failed for {$user}: ".userLogReason($ok));
*/
function userLogReason($val){
	if(is_array($val)){$val=isset($val['auth_error'])?$val['auth_error']:json_encode($val);}
	$val=html_entity_decode(strip_tags((string)$val),ENT_QUOTES);
	$val=preg_replace('/Array object:.*$/is','',$val);
	$val=preg_replace('/:\s*(INSERT|UPDATE|SELECT|DELETE|REPLACE)\b.*$/is','',$val);
	$val=trim(preg_replace('/\s+/',' ',$val)," .\t\r\n");
	if(strlen($val) > 300){$val=substr($val,0,300).'...';}
	return $val;
}
//---------- begin function userLogout ----
/**
* Logs the current user out.
* @return boolean
* @usage
*	userLogout(); //Logs the current user out.
* @author slloyd
* @history - bbarten 2014-01-02 updated documentation
*/
function userLogout(){
	global $USER;
	if(isset($USER['_id'])){
		$ok=commonLogMessage('user',"userLogout - {$USER['username']}");
	}
	sessionDestroy(session_id());
	if(isset($_COOKIE['PHPSESSID'])){
		commonSetCookie('PHPSESSID', null, -1, '/');
	}
	//look for logout trigger
	if(function_exists("_usersLogout") && isUser()){
    	$ok=call_user_func("_usersLogout",$USER);
	}
	$USER=array();
	unset($_SESSION['authcode']);
	unset($_SESSION['authkey']);
	if(isset($_COOKIE['GUID'])){
		commonSetCookie('GUID', null, -1, '/');
	}
	if(isset($_COOKIE['WASQLRP'])){
		commonSetCookie('WASQLRP', null, -1, '/');
	}
	if(isset($_COOKIE['WASQLCP'])){
		commonSetCookie('WASQLCP', null, -1, '/');
	}
	if(isset($_COOKIE['WASQLGUID'])){
		unset($_SERVER['WASQLGUID']);
		unset($_SESSION['WASQLGUID']);
		unset($_COOKIE['WASQLGUID']);
		//setcookie("WASQLGUID", "", time()-3600);
		commonSetCookie('WASQLGUID', null, -1, '/');
	}
	return true;
}

//---------- begin function getUserInfo ----
/**
* returns an array with User Information
* @return array
*	['type'] string                    displays the user type of the user. defaults are Administrator and User
*	['username'] string                displays the username of the user.
*	['icon'] string                    displays the URL of the icon
*	['create_timestamp'] int        displays the timestamp of when the user was created.
*	['created_time'] string            displays the created timestamp in a human readable format
*	['created_seconds']    int            displays the total seconds that have elapsed from the created time to now.
*	['created_age']    string             displays the total time that have elapsed from from the created time to now in a human readable format.
*	['accessed'] string                displays the last time the account was accessed by the user in db datetime format.
*	['accessed_timestamp'] int        displays the timestamp of the time the account was last accessed.
*	['accessed_time'] string        displays the last time the account was accessed by the user in a human readable format.
*	['status'] string                 displays the status of the account in human readable format.
*	['accessed_seconds'] int        displays how long ago the account was accessed in seconds.
*	['accessed_age'] string            displays how long ago the account was accessed in a human readable format.
* @param int $cuser - the userid of the user to be looked up.
* @param int $size    - The size of the icon to be displayed.
* @usage
*	$userArray = getUserInfo(1,16);
*	$username = $userArray['username'];
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
* @history - bbarten 2014-01-02 updated documentation
*/
function getUserInfo($cuser,$size=16){
	if(!is_array($cuser) && isNum($cuser)){
		$cuser=getDBRecord(array('-table'=>'_users','_id'=>$cuser));
    	}
    $utypes=mapDBDvalsToTvals("_users","utype");
    $info=array(
    	'type'=>isset($utypes[$cuser['utype']])?$utypes[$cuser['utype']]:'unknown',
    	'username'=>$cuser['username']
		);
	//set user icon based on admin or not
	if($cuser['utype']==0){
		$info['class']='icon-user-admin w_danger w_big';
    }
    else{
		$info['class']='icon-user w_big w_grey';
    }
    $nowstamp=time();
    $timestamp=$nowstamp-300;
    if(!is_array($cuser)){
		//no such user?
		$info['status']="No such user";
		return $info;
		}
	if(strlen($cuser['_cdate'])){
		$info['created_timestamp']=strtotime($cuser['_cdate']);
		$info['created_time']=date("D M jS Y g:i a",$info['created_timestamp']);
		$info['created_seconds']=$nowstamp - $info['created_timestamp'];
		$info['created_age']=verboseTime($info['created_seconds']);
		if(!strlen(trim($info['created_age']))){$info['created_age']="0 seconds";}
		}
	//inactive?
    if(isset($cuser['active']) && $cuser['active']==0){
		//inactive
		$info['status']="Inactive";
		//set user icon based on admin or not
		if($cuser['utype']==0){
			$info['class']='icon-user-admin w_info';
	    }
	    else{
			$info['class']='icon-user w_lgrey';
	    }

		return $info;
		}
	//never logged in
    if(!strlen($cuser['_adate'])){
		//Never logged In?
		$info['status']="Never logged in";
		if($cuser['utype']==0){
			$info['class']='icon-user-admin w_warning';
	    }
	    else{
			$info['class']='icon-user w_danger';
	    }
        //$info['status'] .= " - Created {$info['created_age']} ago on {$info['created_time']}";
		return $info;
		}
	//age of user
	$info['accessed']=$cuser['_adate'];
	$info['accessed_timestamp']=strtotime($cuser['_adate']);
	$info['accessed_time']=date("D M jS Y g:i a",$info['accessed_timestamp']);

	//online or offline
	if($info['accessed_timestamp'] > $timestamp){
		//online
		$info['status']="Online";
    }
    else{
		//offline
		$info['status']="Offline";
    }
    $info['accessed_seconds']=$nowstamp - $info['accessed_timestamp'];
	$info['accessed_age']=verboseTime($info['accessed_seconds']);
	if(!strlen(trim($info['accessed_age']))){$info['accessed_age']="0 seconds";}
	//$info['status'] .= " - Last Accessed {$info['accessed_age']} ago on {$info['accessed_time']}";
	return $info;
}

//---------- begin function userValue ----
/**
* returns a single user value. If multiple values are passed in then it returns the first one with a value.
* @return mixed
* @param field mixed - array of fields or comma separated list of field or just a field.
* @usage
* 	userValue('username');
*	userValue('firstname,username');
* @author slloyd
* @history - bbarten 2014-01-02 added documentation
*/
function userValue($fields){
	global $USER;
	if(!is_array($fields)){$fields=preg_split('/\,/',$fields);}
	foreach($fields as $field){
		$field=trim($field);
		if(isset($USER[$field]) && strlen(trim($USER[$field]))){
			return $USER[$field];
		}
	}
}

//---------- begin function isUser ----
/**
* returns  true if a user is logged in
* @return boolean
* @usage
*	if(isUser()){...}
* @author slloyd
*/
function isUser(){
	global $USER;
	if(isset($USER['_id']) && isNum($USER['_id'])){return true;}
	return false;
}

//---------- begin function userProfileForm ----
/**
* returns a form that a user can use to edit their data if logged in. If not logged in, returns a login form.
* @return string
* @param array $params - any additional parameters to be included.
* 	See AddEditDBForm for additional params
* @usage
*	userProfileForm();  returns an HTML form to change profile data
* @author slloyd
* @history - bbarten 2014-01-02 added documentation
*/
function userProfileForm($params=array()){
	if(!isUser()){return userLoginForm($params);}
	global $USER;
	$params['-table']="_users";
	$params['_id']=$USER['_id'];
	return addEditDBForm($params);
}

//---------- begin function encodeUserAuthCode ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function encodeUserAuthCode($id=0){
	global $USER;
	global $CONFIG;
	if($id==0 || (isset($USER['_id']) && $id==$USER['_id'])){
		$rec=$USER;
		$id=$USER['_id'];
	}
	else{$rec=getDBRecord(array('-table'=>'_users','_id'=>$id,'-fields'=>'password,username,_id'));}
	$pw=userIsEncryptedPW($rec['password'])?userDecryptPW($rec['password']):$rec['password'];
	$cryptkey=userGetUserCryptKey($id);
	$auth=array(
		str_replace(':','',crypt($CONFIG['dbname'],$cryptkey)),
		str_replace(':','',crypt($rec['username'],$cryptkey)),
	    str_replace(':','',crypt($pw,$cryptkey))
	    );
	$code=encodeBase64(implode(':',$auth));
	return $code;
}
//---------- begin function userGetUserCryptKey ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userGetUserCryptKey($id){
	return "abcde7890fghik{$id}lmnopqr456stu=vwxyz{$id}ABCDEFGHIK{$id}LMNOPQR123!STUVWXYZ{$id}";

}
//---------- begin function userLoginForm ----
/**
* returns the User Login Form.
* @return string
* @param array $params - any additional parameters to be included.
*	[-title] text - sets a title above the login form. No Default
*	[-form_action] text - sets the action attribute in the form tag. Defauls to the current page you are viewing
*	[-form_onsubmit] text - sets the onsubmit attribute in the form tag. Default is "return submitForm(this);"
*	[-form_class] text - sets the class attribute in the form tag. Default is "w_form"
*	[-form_name] text - sets the name attribute in the form tag. Default is "login"
*	[-form_id] text - sets the id attribute in the form tag. Default is "loginform"
*	[-form_method] text - sets the method attribute in the form tag. Default is "POST"
*	[-form_style] text - sets the style attribute in the form tag. No Default
*	[-username_name] text - sets the name for the username field. Supported options are username,email,phone. Default is "username"
*	[-username_text] text - sets the placeholder text for the username field. Default is "Username"
*	[-username_class] text - sets the class for the username field. Default is "browser-default w_input-append"
*	[-username_style] text - sets the style for the username field. No Default
*	[-username_id] text - sets the id for the username field. Default is "loginform_username"
*	[-username_title] text - sets the title attribute for the username field. No Default
*	[-username_pre_text] text - sets the icon prepended before the username field . Default is <span class="icon-user"></span>
*	[-username_pre_class] text - sets the icon class of the icon prepended before the username field . Default is "icon-user"
*	[-username_pre_style] text - sets the icon style of the icon prepended before the username field . No Default
*	[-username_pre_id] text - sets the icon id of the icon prepended before the username field . No Default
*	[-username_pre_title] text - sets the title attribute. No Default
*	[-username_post_text] text - sets the icon appended after the username field . No Default
*	[-username_post_class] text - sets the icon class of the icon appended after the username field . No Default
*	[-username_post_style] text - sets the icon style of the icon appended after the username field . No Default
*	[-username_post_id] text - sets the icon id of the icon appended after the username field . No Default
*	[-username_post_title] text - sets the title attribute. No Default
*	[-password_text] text - sets the placeholder text for the password field. Default is "password"
*	[-password_class] text - sets the class for the password field. Default is "browser-default w_input-append"
*	[-password_style] text - sets the style for the password field. No Default
*	[-password_id] text - sets the id for the password field. Default is "loginform_password"
*	[-password_title] text - sets the title attribute. No Default
*	[-password_pre_text] text - sets the icon prepended before the password field . Default is <span class="icon-lock"></span>
*	[-password_pre_class] text - sets the icon class of the icon prepended before the password field . Default is "icon-lock"
*	[-password_pre_style] text - sets the icon style of the icon prepended before the password field . No Default
*	[-password_pre_id] text - sets the icon id of the icon prepended before the password field . No Default
*	[-password_pre_title] text - sets the title attribute. No Default
*	[-password_post_text] text - sets the icon appended after the password field . No Default
*	[-password_post_class] text - sets the icon class of the icon appended after the password field . No Default
*	[-password_post_style] text - sets the icon style of the icon appended after the password field . No Default
*	[-password_post_id] text - sets the icon id of the icon appended after the password field . No Default
*	[-password_post_title] text - sets the title attribute. No Default
*	[-remind_text] text - sets the text for the "remind me" link. Default is "Remind Me". If blank then no remind link will be shown
*	[-remind_class] text - sets the class for the remind link. No Default
*	[-remind_style] text - sets the class for the remind link. No Default
*	[-remind_id] text - sets the id for the remind link. No Default
*	[-remind_title] text - sets the title attribute. Default is "Click here if you need your login information emailed to you."
*	[-login_text] text - sets the text for the login button. Default is "Login".
*	[-login_class] text - sets the class for the login button. No Default
*	[-login_style] text - sets the class for the login button. No Default
*	[-login_id] text - sets the id for the login button. No Default
*	[-login_title] text - sets the title attribute. No Default
*	Additional params are passed through as hidden key/value pairs
* @usage
*	userLoginForm();
* @author slloyd
* @history - bbarten 2014-01-02 updated documentation
*/
function userLoginForm($params=array()){
	global $PAGE;
	global $CONFIG;
	//setup the default params values
	$defaults=array(
		'-title'				=> '',
		'-form_action'			=> isset($_SERVER['REQUEST_URI'])?$_SERVER['REQUEST_URI']:"/{$PAGE['name']}",
		'-form_onsubmit'		=> "return submitForm(this);",
		'-form_class'			=> "w_form",
		'-form_name'			=> "loginform",
		'-form_id'				=> "loginform",
		'-form_method'			=> "POST",
		'-form_style'			=> '',
		'-form_title'			=> '',
		'-username_name'		=> 'username',
		'-username_text'		=> 'Username',
		'-username_class'		=> 'wacss_input',
		'-username_style'		=> '',
		'-username_id'			=> 'loginform_username',
		'-username_pre_text'	=> '',
		'-username_pre_class'	=> 'icon-user w_biggest',
		'-username_pre_style'	=> 'align-self:center;margin-right:3px;',
		'-username_pre_id'		=> '',
		'-username_pre_title'	=> '',
		'-username_post_text'	=> '',
		'-username_post_class'	=> '',
		'-username_post_style'	=> '',
		'-username_post_id'		=> '',
		'-username_post_title'	=> '',
		'-password_text'		=> 'password',
		'-password_class'		=> 'wacss_input',
		'-password_style'		=> '',
		'-password_id'			=> 'loginform_password',
		'-password_pre_text'	=> '',
		'-password_pre_class'	=> 'icon-lock w_biggest',
		'-password_pre_style'	=> 'align-self:center;margin-right:3px;',
		'-password_pre_id'		=> '',
		'-password_pre_title'	=> '',
		'-password_post_text'	=> '',
		'-password_post_class'	=> 'icon-eye',
		'-password_post_style'	=> 'align-self:center;margin-left:3px;',
		'-password_post_id'		=> '',
		'-password_post_title'	=> '',
		'-remind_text'			=> 'Remind Me',
		'-remind_class'			=> 'w_small w_gray',
		'-remind_style'			=> 'text-decoration:none;margin-left:30px;',
		'-remind_id'			=> '',
		'-remind_title'			=> 'Click here if you need your login information emailed to you.',
		'-login_text'			=> 'Login',
		'-login_class'			=> 'wacss_button is-info',
		'-login_style'			=> '',
		'-login_id'				=> '',
		'-login_title'			=> ''
	);
	//username or email allowed (config.xml: login_allow_email=1): friendlier placeholder
	if(!empty($CONFIG['login_allow_email']) && strtolower($params['-username_name'])=='username' && !isset($params['-username_text']) && !isset($CONFIG['username_text'])){
		$params['-username_text']='Username or Email';
	}
	//check for email and phone names
	switch(strtolower($params['-username_name'])){
		case 'email':
			if(!isset($params['-username_text'])){
				$params['-username_text']='email address';
			}
			if(!isset($params['-username_pre_class'])){
				$params['-username_pre_class']='icon-mail w_biggest';
			}
		break;
		case 'phone':
			if(!isset($params['-username_text'])){
				$params['-username_text']='phone number';
			}
			if(!isset($params['-username_pre_class'])){
				$params['-username_pre_class']='icon-phone w_biggest';
			}
		break;
	}
	//set params to default if they do not exist
	foreach($defaults as $key=>$val){
    	if(!isset($params[$key])){
    		$xkey=preg_replace('/^\-/','',$key);
    		if(isset($CONFIG[$xkey])){
    			$params[$key]=$CONFIG[$xkey];
    		}
    		else{
    			$params[$key]=$val;
    		}
    	}
	}
	//return printValue($params);
	//plivo?
	if($params['-username_name']=='phone' && (isset($CONFIG['plivo_auth_id']) || isset($CONFIG['plivo_auth_token']) || isset($CONFIG['plivo_from']))){
		$ok=loadExtras('plivo');
		if(!isset($CONFIG['plivo_loaded'])){
			echo $ok;exit;
		}
		if(!strlen($params['-username_post_text'])){
			$params['-username_post_text']='<button type="button" id="'.$params['-form_name'].'_send_phone_auth" data-username_id="'.$params['-username_id'].'" onclick="formSendPhoneAuth(this);" style="margin-left:3px;" class="btn button">Send Auth</button>';
		}

	}
	//backward compatibility settings
	if(isset($params['-username_title'])){$params['-username_text']=$params['-username_title'];unset($params['-username_title']);}
	if(isset($params['-password_title'])){$params['-password_text']=$params['-password_title'];unset($params['-password_title']);}
	if(isset($params['-login_title'])){$params['-title']=$params['-login_title'];unset($params['-login_title']);}
	elseif(isset($params['-message'])){$params['-title']=$params['-message'];unset($params['message']);}
	if(isset($params['_action'])){$params['-form_action']=$params['_action'];unset($params['_action']);}
	//If no title and using LDAP
	if(!isset($params['-title'])){
		if(isset($CONFIG['-login_title'])){$params['-title']=$CONFIG['login_title'];}
		elseif(isset($CONFIG['authhost'])){
			$params['-title'] .= '<div class="w_big"><b class="w_red">Note: </b>Use your "'.$CONFIG['authhost'].'" credentials.</div>'.PHP_EOL;
		}
		elseif(isset($CONFIG['authldap']) && (!isset($CONFIG['authldap_network']) || stringBeginsWith($_SERVER['REMOTE_ADDR'],$CONFIG['authldap_network']))){
			$params['-title'] .= '<div class="w_big"><b class="w_red">Note: </b>Use your LDAP "'.$CONFIG['authldap'].'" credentials.</div>'.PHP_EOL;
		}
		elseif(isset($CONFIG['authldaps']) && (!isset($CONFIG['authldap_network']) || stringBeginsWith($_SERVER['REMOTE_ADDR'],$CONFIG['authldap_network']))){
			$params['-title'] .= '<div class="w_big"><b class="w_red">Note: </b>Use your LDAP "'.$CONFIG['authldaps'].'" credentials.</div>'.PHP_EOL;
		}
		elseif(isset($CONFIG['auth365'])){
			$params['-title'] .= '<div class="w_big"><b class="w_red">Note: </b>Use your portal.office365.com credentials.</div>'.PHP_EOL;
		}
	}
	//return the user Login form
	$form='';
	$form .= '<div style="clear:both;">'.PHP_EOL;
	//beginning form tag
	$attributes=array('id','name','style','class','method','action','onsubmit');
	$form .= '<form';
	foreach($attributes as $key){
		$key1="-{$key}";
		$key2="-form_{$key}";
		if(isset($params[$key1]) && strlen($params[$key1])){
			$form .= " {$key}=\"{$params[$key1]}\"";
		}
		elseif(isset($params[$key2]) && strlen($params[$key2])){
			$form .= " {$key}=\"{$params[$key2]}\"";
		}
	}
	$form .= ">".PHP_EOL;
	$attributes=array('id','style','class','title');
	$form .= '	<input type="hidden" name="_login" value="1">'.PHP_EOL;
	$form .= '	<input type="hidden" name="_pwe" value="1">'.PHP_EOL;
	//title
    if(strlen($params['-title'])){
		$form .= '<div>'.$params['-title'].'</div>'.PHP_EOL;
    }
    $form .= '<div style="max-width:300px;margin-left:10px;">'.PHP_EOL;
    //username div
	$form .= '	<div style="display:flex;flex-direction:row;justify-content:flex-start;margin-top:5px;">'.PHP_EOL;
	//username_pre
	$prefix='-username_pre';
	if(strlen($params["{$prefix}_text"])){
		$form .= '<div style="display:flex;">'.$params["{$prefix}_text"].'</div>';
	}
	else{
		$form .= '<div style="display:flex;"><span';
		$tagopts=array();
		foreach($attributes as $key){
			$tkey="{$prefix}_{$key}";
			if(isset($params[$tkey]) && strlen($params[$tkey])){
				$tagopts[$key]=$params[$tkey];
			}
		}
		$form .= setTagAttributes($tagopts);
		$form .= "></span></div>".PHP_EOL;
	}
	//username
	$prefix='-username';
	$tagopts=array('placeholder'=>$params["{$prefix}_text"]);
	foreach($attributes as $key){
		$tkey="{$prefix}_{$key}";
		if(isset($params[$tkey]) && strlen($params[$tkey])){
			$tagopts[$key]=$params[$tkey];
		}
	}
	switch(strtolower($params['-username_name'])){
		case 'email':
			$tagopts['-type']='email';
			$form .= '		'.buildFormText('email',$tagopts);
		break;
		case 'phone':
			$tagopts['-type']='tel';
			$form .= '		'.buildFormText('phone',$tagopts);
		break;
		default:
			//defaults to username
			$form .= '		'.buildFormText('username',$tagopts);
		break;
	}

	//username_post
	$prefix='-username_post';
	if(strlen($params["{$prefix}_text"])){
		$form .= '<div style="display:flex;">'.$params["{$prefix}_text"].'</div>';
	}
	else{
		$form .= '<div style="display:flex;"><span';
		$tagopts=array();
		foreach($attributes as $key){
			$tkey="{$prefix}_{$key}";
			if(isset($params[$tkey]) && strlen($params[$tkey])){
				$tagopts[$key]=$params[$tkey];
			}
		}
		$form .= setTagAttributes($tagopts);
		$form .= "></span></div>".PHP_EOL;
	}
	$form .= '	</div>'.PHP_EOL;
	//password div
	$form .= '	<div style="display:flex;flex-direction:row;justify-content:flex-start;margin-top:5px;">'.PHP_EOL;
	//password_pre
	$prefix='-password_pre';
	if(strlen($params["{$prefix}_text"])){
		$form .= '<div style="display:flex;">'.$params["{$prefix}_text"].'</div>';
	}
	else{
		$form .= '<div style="display:flex;"><span';
		$tagopts=array();
		foreach($attributes as $key){
			$tkey="{$prefix}_{$key}";
			if(isset($params[$tkey]) && strlen($params[$tkey])){
				$tagopts[$key]=$params[$tkey];
			}
		}
		$form .= setTagAttributes($tagopts);
		$form .= "></span></div>".PHP_EOL;
	}
	//password
	$prefix='-password';
	$tagopts=array('required'=>'required','placeholder'=>$params["{$prefix}_text"]);
	foreach($attributes as $key){
		$tkey="{$prefix}_{$key}";
		if(isset($params[$tkey]) && strlen($params[$tkey])){
			$tagopts[$key]=$params[$tkey];
		}
	}
	$tagopts['data-show_icon']=1;
	$form .= '		'.buildFormPassword('password',$tagopts);
	$form .= '	</div>'.PHP_EOL;
	//remind me and login
	$form .= '	<div style="display:flex;flex-direction:row;justify-content:space-between;margin-top:10px;">'.PHP_EOL;
	//remind
	$prefix='-remind';
	if(strlen($params["{$prefix}_text"])){
		$form .= '<a href="#" onClick="remindMeForm(document.'.$params['-form_name'].'.username.value);return false;"';
		$tagopts=array();
		foreach($attributes as $key){
			$tkey="{$prefix}_{$key}";
			if(isset($params[$tkey]) && strlen($params[$tkey])){
				$tagopts[$key]=$params[$tkey];
			}
		}
		$form .= setTagAttributes($tagopts);
		$form .= ">{$params["{$prefix}_text"]}</a>".PHP_EOL;
	}
	//login
	$prefix='-login';
	if(strlen($params["{$prefix}_text"])){
		$form .= '<button type="submit"';
		$tagopts=array();
		foreach($attributes as $key){
			$tkey="{$prefix}_{$key}";
			if(isset($params[$tkey]) && strlen($params[$tkey])){
				$tagopts[$key]=$params[$tkey];
			}
		}
		$form .= setTagAttributes($tagopts);
		$form .= ">{$params["{$prefix}_text"]}</button>".PHP_EOL;
	}
	$form .= '	</div>'.PHP_EOL;

	$form .= '</div>'.PHP_EOL;
	//passthru params
	$form .= '<div style="display:none;" id="passthru">'.PHP_EOL;
	foreach($params as $key=>$val){
		if(stringBeginsWith($key,'-')){continue;}
		$form .= '	<textarea name="'.$key.'">'.$val.'</textarea>'.PHP_EOL;
    }
    $form .= '</div>'.PHP_EOL;
	$form .= '</form>'.PHP_EOL;
	if(!isset($params['-focus']) || $params['-focus'] == 'username'){
		$form .= buildOnLoad("document.{$params['-form_name']}.username.focus();");
	}
	if(isset($_REQUEST['_login_error'])){
		$form .= '<div class="w_small w_red">ERROR: '.$_REQUEST['_login_error'].'</div>'.PHP_EOL;
	}
	$form .= '</div>'.PHP_EOL;
	return $form;
}
//---------- begin function wpassSalt ----
/**
* returns a base salt component for encrypting wpass entries. Never change this.
* @return string
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function wpassSalt(){
	return 'W8P2A4S0S?S%A#L@T!';
}
//---------- begin function wpassEncrypt ----
/**
* encrypts wpass entries.
* @param string
* @return string
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function wpassEncrypt($str){
	$salt=wpassSalt();
	return encrypt($str,$salt);
}
//---------- begin function wpassDecrypt ----
/**
* decrypts wpass entries.
* @param string
* @return string
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function wpassDecrypt($encstr){
	$salt=wpassSalt();
	return decrypt($encstr,$salt);
}
//---------- begin function wpassEncryptArray ----
/**
* encrypts entire wpass record or add/edit options.
* @param array
* @return array
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function wpassEncryptArray($rec=array()){
	$salt=wpassSalt();
	$encrypted_keys=array('user','pass','url','notes');
	foreach($rec as $key=>$val){
    	if(in_array($key,$encrypted_keys)){
        	$rec[$key]=wpassEncrypt($rec[$key]);
		}
	}
	return $rec;
}
//---------- begin function wpassDecryptArray ----
/**
* decrypts entire wpass record
* @param array
* @return array
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function wpassDecryptArray($rec=array()){
	$salt=wpassSalt();
	$encrypted_keys=array('user','pass','url','notes');
	foreach($rec as $key=>$val){
    	if(in_array($key,$encrypted_keys)){
        	$rec[$key]=wpassDecrypt($rec[$key]);
		}
	}
	return $rec;
}
//---------- begin function wpassGetCategories ----
/**
* returns current users wpass categories from database
* @return string
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function wpassGetCategories($str=1){
	global $USER;
	if(!isNum($USER['_id'])){return '';}
	$query="select distinct(category) from _wpass where _cuser={$USER['_id']} order by category";
	$recs=getDBRecords(array('-query'=>$query,'-index'=>'category'));
	if(!is_array($recs)){return '';}
	if($str==1){
		return implode("\r\n",array_keys($recs));
	}
	return array_keys($recs);
}
//---------- begin function wpassModule ----
/**
* returns the wpass module - allows you to embed it on your site
* @return string
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function wpassModule(){
	global $USER;
	if(!isNum($USER['_id'])){return '';}
	if(!isDBTable('_wpass')){createWasqlTables('_wpass');}
	$rtn =  '<div class="w_wpass" style="z-index:998;position:relative;display:table-cell;">'.PHP_EOL;
	$rtn .= '	<input id="wpass_search" class="w_form-control" value="" list="wpass_datalist" oninput="return wpassInput(this.value);" style="width:40px;" onfocus="this.style.width=\'250px\';" onblur="this.style.width=\'40px\';" placeholder="wPass search" />'.PHP_EOL;
	$rtn .= '	<img onclick="wpassInput(0);" title="click to add new wPass record" class="w_pointer w_middle" src="/wfiles/_wpass.png" alt="add" />'.PHP_EOL;
	$rtn .= '	<div id="wpass_info" style="z-index:999;position:absolute;top:30px;right:0px;background:#FFF;"></div>'.PHP_EOL;
	$rtn .= '	<div style="display:none;"><div id="wpass_nulldiv"></div></div>'.PHP_EOL;
	$query="select _id,category,title from _wpass where users like '{$USER['_id']}:%' or users like '%:{$USER['_id']}' or users like '{$USER['_id']}' or users like '%:{$USER['_id']}:%' or  _cuser={$USER['_id']} order by category,title";
	$recs=getDBRecords(array('-query'=>$query));
	$rtn .= '	<datalist id="wpass_datalist">'.PHP_EOL;
	if(is_array($recs)){
		foreach($recs as $rec){
			$rtn .= '	<option value="'.$rec['_id'].'">'."{$rec['category']} - {$rec['title']}".'</option>'.PHP_EOL;
    	}
	}
    $rtn .= '	</datalist>'.PHP_EOL;
	$rtn .= '</div>'.PHP_EOL;
	return $rtn;
}
//---------- begin function wpassInfo ----
/**
* @param id int
* @return string
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function wpassInfo($id){
	global $USER;
	if(!isNum($USER['_id'])){return '';}
	$rtn='';
	if($id==0){
    	//add
    	$rtn .= '<div class="w_right w_pointer w_red w_padright" onclick="setText(\'wpass_info\',\'\');">close</div>'.PHP_EOL;
    	$rtn .= '<div class="w_bold" style="font-size:24px;font-family:arial;color:#ceb78b;"><img src="/wfiles/iconsets/32/keylock.png" class="w_middle" alt="new" /> New wPass Record</div>'.PHP_EOL;
    	$rtn .= addEditDBForm(array(
			'-table'=>'_wpass',
			'-name'=> '_wpass_addedit',
			'-action'=>'/php/index.php',
			'_wpass_addedit'=>1,
			'-fields'	=> "category:title,user:pass,url,notes,users",
			'-onsubmit'=>"ajaxSubmitForm(this,'wpass_info');return false;"
		));
		$rtn .= '<div class="w_smaller"> - Fields marked with ** are stored in the database encrypted</div>'.PHP_EOL;
		$rtn .= '<div class="w_smaller"> - only the creator of this record can edit it.</div>'.PHP_EOL;
		$rtn .= '<div class="w_right w_pointer w_red w_padright" onclick="setText(\'wpass_info\',\'\');">close</div>'.PHP_EOL;
	}
	else{
		$rec=getDBRecord(array(
			'-table'	=> '_wpass',
			'_id'		=> $_REQUEST['_wpass'],
			'-relate'	=> array('_cuser'=>'_users','_euser'=>'_users')
		));
		if(isset($rec['_id'])){
			$users_list=preg_split('/\:/',$rec['users']);
			if($rec['_cuser'] != $USER['_id'] && !in_array($USER['_id'],$users_list)){
            	$rtn .= '<div class="w_bold" style="font-size:24px;font-family:arial;color:#ceb78b;"><img src="/wfiles/iconsets/32/keylock.png" class="w_middle" alt="denied" /> Denied Access</div>'.PHP_EOL;
			}
			$rtn .= '<div class="w_right w_pointer w_red w_padright" onclick="setText(\'wpass_info\',\'\');">close</div>'.PHP_EOL;
			$rtn .= '<div class="w_bold" style="font-size:24px;font-family:arial;color:#ceb78b;"><img src="/wfiles/iconsets/32/keylock.png" class="w_middle" alt="edit" /> Edit wPass Record</div>'.PHP_EOL;
			$editopts=array(
				'-table'=>'_wpass',
				'-name'=> '_wpass_addedit',
				'_id'	=> $rec['_id'],
				'-action'=>'/php/index.php',
				'_wpass_addedit'=>1,
				'-fields'	=> "category:title,user:pass,url,notes",
				'-onsubmit'=>"ajaxSubmitForm(this,'wpass_info');return false;"
			);
			if($rec['_cuser']==$USER['_id']){
            	$editopts['-fields']="category:title,user:pass,url,notes,users";
			}
			else{
            	$editopts['-hide']="clone,delete,reset,save";
			}
	    	$rtn .= addEditDBForm($editopts);
			$rtn .= '<div class="w_smaller"> - Fields marked with ** are stored in the database encrypted</div>'.PHP_EOL;
			$rtn .= '<div class="w_smaller"> - only the creator of this record can edit it.</div>'.PHP_EOL;
			if($rec['_cuser']==$USER['_id']){
				$rtn .= '<div class="w_smaller"> - Created by you on '.$rec['_cdate'].'</div>'.PHP_EOL;
			}
			else{
            	$rtn .= '<div class="w_smaller"> - Created by '."{$rec['_cuser_ex']['firstname']} {$rec['_cuser_ex']['lastname']}".' on '.$rec['_cdate'].'</div>'.PHP_EOL;
			}
			if(strlen($rec['_edate']) && isset($rec['_euser_ex']['firstname'])){
            	$rtn .= '<div class="w_smaller"> - Last edited by '."{$rec['_euser_ex']['firstname']} {$rec['_euser_ex']['lastname']}".' on '.$rec['_cdate'].'</div>'.PHP_EOL;
			}
			$rtn .= '<div class="w_right w_pointer w_red w_padright" onclick="setText(\'wpass_info\',\'\');">close</div>'.PHP_EOL;
		}
		else{
			$rtn .= '<div class="w_bold" style="font-size:24px;font-family:arial;color:#ceb78b;"><img src="/wfiles/iconsets/32/keylock.png" class="w_middle" alt="no record" /> No such record</div>'.PHP_EOL;
		}
	}
	return $rtn;
}
//---------- begin function wguidSalt ----
/**
* returns a base salt component for encrypting wguid entries. Never change this.
* @return string
* @author slloyd
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function wguidSalt(){
	return 'W85Q1U53R?S%A#L@T!';
}