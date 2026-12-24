<?php
/*
	Sign-in tokens for _auth, _tauth, _sessionid, apikey and the login cookie. All are JWTs (HS256) signed with a
	secret this server keeps, so they cannot be made from anything in the source code, and none holds a password.

	Claims:	sub	user _id
			aud	hash of the database name, so a token from one database is refused by another
			use	auth, apikey, readsql, tauth, session or cookie - one kind is not accepted as another
			ver	changes when the username or password changes, which cancels that user's tokens
			iat, exp	on tauth, session and cookie tokens; auth, apikey and readsql tokens do not expire

	The secret is $CONFIG['auth_secret'] (32 characters or more) when config.xml sets it. Otherwise a random one is
	made on first use and kept in the _authkey table of each database. Deleting that row cancels every token.
*/

//---------- begin function userTokenEncode ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe base64url encode
*/
function userTokenEncode($bytes){
	return rtrim(strtr(base64_encode($bytes),'+/','-_'),'=');
}
//---------- begin function userTokenDecode ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe base64url decode a JSON part of a token into an array, or null
*/
function userTokenDecode($str){
	$arr=json_decode((string)base64_decode(strtr($str,'-_','+/'),true),true);
	return is_array($arr)?$arr:null;
}
//---------- begin function userTokenSecret ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe the signing secret for the current database, or an empty string when there is none
*/
function userTokenSecret(){
	global $CONFIG;
	static $cache=array();
	if(isset($CONFIG['auth_secret']) && strlen($CONFIG['auth_secret']) >= 32){return $CONFIG['auth_secret'];}
	//cron works through several databases in one run, so remember one secret for each
	$key=(isset($CONFIG['dbhost'])?$CONFIG['dbhost']:'').'|'.(isset($CONFIG['dbname'])?$CONFIG['dbname']:'');
	if(isset($cache[$key])){return $cache[$key];}
	if(isset($CONFIG['auth_secret']) && strlen($CONFIG['auth_secret'])){
		commonLogMessage('user',"auth_secret in config.xml is ignored: it has ".strlen($CONFIG['auth_secret'])." characters and needs 32 or more. Using the _authkey table instead.");
	}
	$secret=isDBTable('_authkey')?userTokenStoredSecret():'';
	if(!strlen($secret)){
		//either statement fails harmlessly when another request got there first
		executeSQL("CREATE TABLE _authkey (id integer NOT NULL PRIMARY KEY, secret varchar(100) NOT NULL)");
		$new=bin2hex(random_bytes(32));
		executeSQL("INSERT INTO _authkey (id,secret) VALUES (1,'{$new}')");
		$secret=userTokenStoredSecret();
	}
	if(!strlen($secret)){
		commonLogMessage('user',"No token secret: could not create the _authkey table. Set auth_secret in config.xml.");
		return '';
	}
	$cache[$key]=$secret;
	return $secret;
}
//---------- begin function userTokenStoredSecret ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
*/
function userTokenStoredSecret(){
	$rec=getDBRecord(array('-query'=>"SELECT secret FROM _authkey WHERE id=1",'-nocache'=>1));
	return isset($rec['secret'])?trim($rec['secret']):'';
}
//---------- begin function userTokenAudience ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe identifies the current database. Hashed because for some databases the name is a file path.
*/
function userTokenAudience(){
	global $CONFIG;
	return substr(hash('sha256',strtolower((string)$CONFIG['dbname'])),0,16);
}
//---------- begin function userTokenVersion ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe a value that changes when the user name or password does. It reveals neither.
*/
function userTokenVersion($rec,$secret){
	//hash the password itself, so encrypting a plain one in place does not cancel tokens
	$pw=userIsEncryptedPW($rec['password'])?userDecryptPW($rec['password']):$rec['password'];
	return substr(userTokenEncode(hash_hmac('sha256',"ver|{$rec['_id']}|{$rec['username']}|{$pw}",$secret,true)),0,22);
}
//---------- begin function userTokenCreate ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe create a token
* @param rec mixed - user record or _id. 0 is the current user
* @param use string - auth, apikey, readsql (read-only SQL, php/aisql.php and wamcp only), tauth, session or cookie
* @param [seconds] int - lifetime. 0 means it does not expire
* @return string|null
*/
function userTokenCreate($rec,$use,$seconds=0){
	global $USER;
	global $CONFIG;
	if(is_array($rec)){$id=isset($rec['_id'])?$rec['_id']:0;}
	else{
		$id=$rec;
		if(isNum($id) && $id==0){$id=isset($USER['_id'])?$USER['_id']:0;}
	}
	if(!isNum($id) || $id==0){return null;}
	//the stored record is what the token is checked against later, so sign from it
	$user=getDBRecord(array('-table'=>'_users','_id'=>$id,'-fields'=>'_id,username,password','-nocache'=>1));
	if(!isset($user['_id'])){return null;}
	$secret=userTokenSecret();
	if(!strlen($secret)){return null;}
	$claims=array(
		'sub'=>(int)$user['_id'],
		'aud'=>userTokenAudience(),
		'use'=>$use,
		'ver'=>userTokenVersion($user,$secret)
	);
	if($seconds > 0){
		$claims['iat']=time();
		$claims['exp']=$claims['iat']+$seconds;
	}
	$token=userTokenEncode(json_encode(array('alg'=>'HS256','typ'=>'JWT'))).'.'.userTokenEncode(json_encode($claims));
	return $token.'.'.userTokenEncode(hash_hmac('sha256',$token,$secret,true));
}
//---------- begin function userTokenUser ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe the user a token signs in, or null. The reason for a refusal is in $_REQUEST['_login_error'].
*	The caller still has to check that the user is active.
* @param token string
* @param use string - the only kind of token to accept here
* @return array|null
*/
function userTokenUser($token,$use){
	global $CONFIG;
	$fail=function($why) use ($use){
		$_REQUEST['_login_error']="{$use} token refused - {$why}";
		return null;
	};
	if(!is_string($token)){return $fail('not a token');}
	$parts=explode('.',$token);
	if(count($parts) != 3){return $fail('not a token');}
	$secret=userTokenSecret();
	if(!strlen($secret)){return $fail('no secret');}
	//only HS256 is ever computed: the header cannot choose the algorithm
	$header=userTokenDecode($parts[0]);
	if(!isset($header['alg']) || $header['alg'] !== 'HS256'){return $fail('algorithm');}
	$expected=userTokenEncode(hash_hmac('sha256',"{$parts[0]}.{$parts[1]}",$secret,true));
	if(!hash_equals($expected,$parts[2])){return $fail('signature');}
	$claims=userTokenDecode($parts[1]);
	if(!isset($claims['sub'],$claims['aud'],$claims['use'],$claims['ver']) || !is_int($claims['sub'])){return $fail('claims');}
	if($claims['use'] !== $use){return $fail('wrong kind');}
	if($claims['aud'] !== userTokenAudience()){return $fail('other database');}
	if(!in_array($use,array('auth','apikey','readsql')) && !isset($claims['exp'])){return $fail('no expiry');}
	if(isset($claims['exp']) && time() >= $claims['exp']){return $fail('expired');}
	$rec=getDBRecordById('_users',$claims['sub'],1);
	if(!isset($rec['_id'])){return $fail('no such user');}
	if(!hash_equals(userTokenVersion($rec,$secret),(string)$claims['ver'])){return $fail('the user name or password changed');}
	return $rec;
}
//---------- begin function userTokenSeconds ----
/**
* @exclude  - this function is for internal use only and thus excluded from the manual
* @describe turns a timeout setting such as "2 days", "3 hours" or "5 min" into seconds. A bare number is days.
*/
function userTokenSeconds($setting,$default){
	if(!preg_match('/^\s*([0-9]+)\s*([a-z]*)/i',(string)$setting,$m) || $m[1]==0){return $default;}
	$units=array('mi'=>60,'h'=>3600,'d'=>86400,'w'=>604800,'mo'=>2592000,'y'=>31536000);
	$unit=strtolower($m[2]);
	foreach($units as $prefix=>$seconds){
		if(strlen($unit) && strpos($unit,$prefix)===0){return (int)$m[1]*$seconds;}
	}
	return (int)$m[1]*86400;
}
?>
