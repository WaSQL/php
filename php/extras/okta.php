<?php
/********************************
 * Okta login for WaSQL, using OpenID Connect (OIDC)
 *
 * Authorization code flow with PKCE, state and nonce. The signed ID token is checked against the keys the Okta
 * server publishes, then the profile is read from the userinfo endpoint.
 *
 * Config settings (backend: Configuration > User Authentication):
 *	okta_metadata_url  - https://{org}.okta.com or https://{org}.okta.com/oauth2/default (issuer), or its full .well-known URL
 *	okta_client_id, okta_client_secret - from the Okta application (type: Web Application)
 *	okta_redirect_uri  - a page on this site, entered exactly the same as a sign-in redirect URI in Okta
 *
 * The code in php/user.php (userOktaAuth) turns the profile into a _users record.
 ********************************/

class Okta {
	const LOGIN_TTL = 600;		//seconds a person has to finish signing in at Okta
	const MAX_PENDING = 10;		//sign-ins one browser can have open at once (several tabs)
	const CLOCK_SKEW = 120;		//seconds our clock and Okta's may differ

	private static $instance = null;
	private $error = null;
	private $metadata = null;

	public $client_id;
	public $client_secret;
	public $metadata_url;
	public $redirect_uri;
	public $restrict_auto_login_duration = 60; //seconds after a logout before the person is sent to Okta again

	protected function __construct($params) {
		$method=strtolower((string)($params['auth_method'] ?? ''));
		if($method=='saml'){
			throw new Exception('Okta login: SAML is no longer supported. Set up an OpenID Connect web application in Okta and enter its Client ID and Client Secret.');
		}
		foreach(array('client_id','client_secret','metadata_url','redirect_uri') as $k){
			if(!isset($params[$k]) || !strlen(trim((string)$params[$k]))){throw new Exception("Okta login: {$k} is not set.");}
			$this->$k=trim((string)$params[$k]);
		}
		if(isset($params['restrict_auto_login_duration'])){
			$this->restrict_auto_login_duration=(int)$params['restrict_auto_login_duration'];
		}
		$this->metadata_url=self::discoveryURL($this->metadata_url);
	}
	protected function __clone() {}

	/**
	* @describe returns the one Okta object, creating it when needed
	* @param params array - client_id, client_secret, metadata_url, redirect_uri, [restrict_auto_login_duration]
	* @param [authenticate] boolean - also run authenticateUser
	* @return object - throws an Exception when a setting is missing or signing in fails
	*/
	public static function getInstance($params, $authenticate = false) {
		if(self::$instance === null){self::$instance = new Okta($params);}
		if($authenticate){self::$instance->authenticateUser();}
		return self::$instance;
	}

	/**
	* @describe works out where this request is in the sign-in process: logging out, already signed in, returning from Okta, or not signed in.
	*	Redirects (and exits) when the browser has to go somewhere else. When it returns and getAuthenticatedUsername() is blank, nobody is signed in.
	* @return null - throws an Exception when signing in fails
	*/
	public function authenticateUser() {
		if(session_status() !== PHP_SESSION_ACTIVE){@session_start();}
		if(!isset($_SESSION['okta']) || !is_array($_SESSION['okta'])){$_SESSION['okta']=array();}
		//logging out. user.php has already run userLogout, which does not clear the PHP session
		if((isset($_REQUEST['_logout']) && $_REQUEST['_logout']==1) || (isset($_REQUEST['_logoff']) && $_REQUEST['_logoff']==1)){
			$_SESSION['okta']=array('restrict_auto_login'=>time()+$this->restrict_auto_login_duration);
			$this->newSessionId();
			$this->redirect($this->redirect_uri);
		}
		//signed in
		if(!empty($_SESSION['okta']['sub']) && !empty($_SESSION['okta']['username'])){return;}
		//returning from Okta
		if($this->isCallback()){
			try{$return=$this->finishLogin();}
			catch(Exception $e){
				$this->error=$e->getMessage();
				$_SESSION['okta']['error']=$this->error;
				throw $e;
			}
			$this->redirect($return);
		}
		//not signed in. js/css bundles and ajax calls can't follow a redirect to another site
		if(isAjax() || preg_match('/minify\_(css|js)/',(string)($_SERVER['PHP_SELF'] ?? '')) || isset($_REQUEST['_minify_'])){return;}
		if(($_SESSION['okta']['restrict_auto_login'] ?? 0) > time()){return;}
		$this->redirect($this->startLogin());
	}

	/**
	* @describe username of the signed in person, or blank
	* @return string
	*/
	public function getAuthenticatedUsername() {
		return (string)($_SESSION['okta']['username'] ?? '');
	}

	/**
	* @describe the last sign-in error, or null
	* @return string
	*/
	public function getError() {
		return $this->error;
	}

	/**
	* @describe checks an ID token: signature, who issued it, who it is for, when it expires, and that it answers our own request
	* @param token string - the ID token
	* @param keys array - the "keys" list the Okta server publishes
	* @param issuer string
	* @param client_id string
	* @param nonce string - the value sent when the sign-in started
	* @return array - the claims in the token. Throws an Exception when anything is wrong
	*/
	public static function verifyIdToken($token, $keys, $issuer, $client_id, $nonce) {
		$parts=explode('.',(string)$token);
		if(count($parts) != 3){throw new Exception('Okta login: the ID token is not valid.');}
		$header=json_decode((string)self::base64UrlDecode($parts[0]),true);
		$claims=json_decode((string)self::base64UrlDecode($parts[1]),true);
		$signature=self::base64UrlDecode($parts[2]);
		if(!is_array($header) || !is_array($claims) || !is_string($signature)){throw new Exception('Okta login: the ID token is not valid.');}
		//only RS256, which is what Okta uses. Never let the token choose a weaker method
		if(($header['alg'] ?? '') !== 'RS256'){throw new Exception('Okta login: the ID token uses an unexpected signature type.');}
		$pem='';
		foreach((array)$keys as $key){
			if(!is_array($key) || ($key['kty'] ?? '') !== 'RSA' || ($key['use'] ?? 'sig') !== 'sig'){continue;}
			if(!isset($header['kid']) || ($key['kid'] ?? null) !== $header['kid']){continue;}
			$pem=self::rsaKeyToPem($key['n'] ?? '',$key['e'] ?? '');
			break;
		}
		if(!strlen($pem)){throw new Exception('Okta login: the key that signed the ID token was not found.');}
		if(openssl_verify("{$parts[0]}.{$parts[1]}",$signature,$pem,OPENSSL_ALGO_SHA256) !== 1){
			throw new Exception('Okta login: the ID token signature is wrong.');
		}
		if(!is_string($claims['iss'] ?? null) || $claims['iss'] !== $issuer){throw new Exception('Okta login: the ID token came from a different issuer.');}
		$aud=$claims['aud'] ?? array();
		if(!is_array($aud)){$aud=array($aud);}
		if(!in_array($client_id,$aud,true) || (isset($claims['azp']) && $claims['azp'] !== $client_id) || (count($aud) > 1 && !isset($claims['azp']))){
			throw new Exception('Okta login: the ID token is for a different application.');
		}
		if(!is_numeric($claims['exp'] ?? null) || $claims['exp'] < time()-self::CLOCK_SKEW){throw new Exception('Okta login: the ID token has expired.');}
		if(!is_numeric($claims['iat'] ?? null) || $claims['iat'] > time()+self::CLOCK_SKEW){throw new Exception("Okta login: the ID token is dated in the future. Check this server's clock.");}
		if(!strlen((string)$nonce) || !is_string($claims['nonce'] ?? null) || !hash_equals((string)$nonce,$claims['nonce'])){throw new Exception('Okta login: the ID token does not match this sign-in.');}
		if(!is_string($claims['sub'] ?? null) || !strlen($claims['sub'])){throw new Exception('Okta login: the ID token does not name a user.');}
		return $claims;
	}

	//is this request Okta sending the browser back? Other pages may use ?code= or ?state= for their own things
	private function isCallback() {
		if(!isset($_GET['state']) || (!isset($_GET['code']) && !isset($_GET['error']))){return false;}
		$here=(string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'),PHP_URL_PATH);
		$there=(string)parse_url($this->redirect_uri,PHP_URL_PATH);
		return rtrim($here,'/') === rtrim($there,'/');
	}

	//remembers this sign-in in the session and returns the Okta address to send the browser to
	private function startLogin() {
		$metadata=$this->getMetadata();
		$state=bin2hex(random_bytes(16));
		$login=array(
			'nonce'=>bin2hex(random_bytes(16)),
			'verifier'=>bin2hex(random_bytes(32)),
			'return'=>$this->currentPath(),
			'time'=>time()
		);
		$pending=$this->pendingLogins();
		$pending[$state]=$login;
		$_SESSION['okta']['pending']=array_slice($pending,-self::MAX_PENDING,null,true);
		$url=$metadata['authorization_endpoint'];
		return $url.(strpos($url,'?')===false?'?':'&').http_build_query(array(
			'response_type'=>'code',
			'client_id'=>$this->client_id,
			'redirect_uri'=>$this->redirect_uri,
			'scope'=>'openid profile email',
			'state'=>$state,
			'nonce'=>$login['nonce'],
			'code_challenge'=>self::base64UrlEncode(hash('sha256',$login['verifier'],true)),
			'code_challenge_method'=>'S256'
		),'','&');
	}

	//trades the code from Okta for the person's profile, signs them in, and returns the address they first asked for
	private function finishLogin() {
		$pending=$this->pendingLogins();
		$state=is_string($_GET['state'])?$_GET['state']:'';
		if(!strlen($state) || !isset($pending[$state])){throw new Exception('Okta login: this sign-in expired or was not started here. Please try again.');}
		$login=$pending[$state];
		//each sign-in can be answered once
		unset($pending[$state]);
		$_SESSION['okta']['pending']=$pending;
		if(isset($_GET['error'])){
			$msg=is_string($_GET['error'])?$_GET['error']:'error';
			if(isset($_GET['error_description']) && is_string($_GET['error_description'])){$msg.=" - {$_GET['error_description']}";}
			throw new Exception('Okta login: '.self::cleanText($msg));
		}
		$metadata=$this->getMetadata();
		$post=array(
			'grant_type'=>'authorization_code',
			'code'=>is_string($_GET['code'])?$_GET['code']:'',
			'redirect_uri'=>$this->redirect_uri,
			'code_verifier'=>$login['verifier']
		);
		$basic='Authorization: Basic '.base64_encode(rawurlencode($this->client_id).':'.rawurlencode($this->client_secret));
		$token=$this->httpRequest($metadata['token_endpoint'],$post,array($basic));
		if(($token['body']['error'] ?? '') === 'invalid_client'){
			//the Okta application may be set to take the secret in the form instead
			$token=$this->httpRequest($metadata['token_endpoint'],$post+array('client_id'=>$this->client_id,'client_secret'=>$this->client_secret));
		}
		if($token['code'] != 200 || !is_string($token['body']['id_token'] ?? null) || !is_string($token['body']['access_token'] ?? null)){
			throw new Exception('Okta login: no token was returned. '.$this->responseError($token));
		}
		$keys=$this->httpRequest($metadata['jwks_uri']);
		$claims=self::verifyIdToken($token['body']['id_token'],$keys['body']['keys'] ?? array(),$metadata['issuer'],$this->client_id,$login['nonce']);
		$info=$this->httpRequest($metadata['userinfo_endpoint'],null,array("Authorization: Bearer {$token['body']['access_token']}"));
		if($info['code'] != 200 || ($info['body']['sub'] ?? null) !== $claims['sub']){
			throw new Exception('Okta login: the profile could not be read. '.$this->responseError($info));
		}
		$profile=$info['body'];
		$username=$profile['preferred_username'] ?? $profile['email'] ?? '';
		if(!is_string($username) || !strlen(trim($username))){throw new Exception('Okta login: the profile has no username.');}
		//a new session id, so one planted before the sign-in is worthless
		$this->newSessionId();
		$_SESSION['okta']=array('sub'=>$claims['sub'],'username'=>trim($username),'profile'=>$profile);
		return $this->siteURL($login['return']);
	}

	//sign-ins that are still open, oldest first
	private function pendingLogins() {
		$pending=$_SESSION['okta']['pending'] ?? array();
		if(!is_array($pending)){return array();}
		return array_filter($pending,function($login){return is_array($login) && ($login['time'] ?? 0) > time()-self::LOGIN_TTL;});
	}

	//endpoints of the Okta server
	private function getMetadata() {
		if(is_array($this->metadata)){return $this->metadata;}
		$response=$this->httpRequest($this->metadata_url);
		if($response['code'] != 200){throw new Exception('Okta login: the Metadata URL did not answer. '.$this->responseError($response));}
		foreach(array('issuer','authorization_endpoint','token_endpoint','jwks_uri','userinfo_endpoint') as $k){
			if(!is_string($response['body'][$k] ?? null) || !self::isSecureURL($response['body'][$k])){
				throw new Exception("Okta login: the Metadata URL did not return a usable {$k}.");
			}
		}
		$this->metadata=$response['body'];
		return $this->metadata;
	}

	//the address the browser asked for, always on this site
	private function currentPath() {
		if(($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'){return '';}
		return '/'.ltrim(str_replace(array('\\',"\r","\n"),array('/','',''),(string)($_SERVER['REQUEST_URI'] ?? '/')),'/');
	}
	private function siteURL($path) {
		if(!strlen((string)$path)){return $this->redirect_uri;}
		$parts=parse_url($this->redirect_uri);
		return "{$parts['scheme']}://{$parts['host']}".(isset($parts['port'])?":{$parts['port']}":'').$path;
	}

	private function newSessionId() {
		if(session_status() === PHP_SESSION_ACTIVE && !headers_sent()){session_regenerate_id(true);}
	}

	private function redirect($url) {
		session_write_close();
		header('Cache-Control: no-store');
		header("Location: {$url}");
		exit;
	}

	//returns array('code'=>http status,'body'=>decoded json,'error'=>connection error)
	private function httpRequest($url, $post=null, $headers=array()) {
		if(!self::isSecureURL($url)){throw new Exception('Okta login: addresses must start with https://');}
		$headers[]='Accept: application/json';
		$ch=curl_init($url);
		curl_setopt_array($ch,array(
			CURLOPT_RETURNTRANSFER=>true,
			CURLOPT_FOLLOWLOCATION=>false,
			CURLOPT_CONNECTTIMEOUT=>10,
			CURLOPT_TIMEOUT=>20,
			CURLOPT_SSL_VERIFYPEER=>true,
			CURLOPT_SSL_VERIFYHOST=>2,
			CURLOPT_HTTPHEADER=>$headers
		));
		if(is_array($post)){curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($post,'','&'));}
		$body=curl_exec($ch);
		$json=json_decode((string)$body,true);
		return array('code'=>(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),'body'=>is_array($json)?$json:array(),'error'=>curl_error($ch));
	}

	//a short reason that is safe to log and show: never the request, which holds the client secret
	private function responseError($response) {
		if(strlen($response['error'])){return self::cleanText($response['error']);}
		$msg=$response['body']['error_description'] ?? $response['body']['error'] ?? $response['body']['errorSummary'] ?? '';
		return self::cleanText("(HTTP {$response['code']}) ".(is_string($msg)?$msg:''));
	}
	private static function cleanText($str) {
		return trim(substr(preg_replace('/[^\w\s\.\,\:\;\-\(\)\/\'\@]+/',' ',(string)$str),0,200));
	}

	//https only. Plain http is allowed for this same machine, for testing
	private static function isSecureURL($url) {
		$parts=parse_url((string)$url);
		if(!is_array($parts) || !isset($parts['scheme'],$parts['host'])){return false;}
		return strtolower($parts['scheme'])==='https' || (strtolower($parts['scheme'])==='http' && in_array($parts['host'],array('127.0.0.1','localhost'),true));
	}

	//accepts the issuer address, or either kind of .well-known address
	private static function discoveryURL($url) {
		$url=preg_replace('/[\?\#].*$/','',$url);
		$url=preg_replace('/\/\.well-known\/.*$/','',$url);
		return rtrim($url,'/').'/.well-known/openid-configuration';
	}

	private static function base64UrlEncode($str) {
		return rtrim(strtr(base64_encode($str),'+/','-_'),'=');
	}
	private static function base64UrlDecode($str) {
		return base64_decode(strtr((string)$str,'-_','+/'),true);
	}

	//builds the PEM form of an RSA public key, which openssl needs, from its modulus and exponent
	private static function rsaKeyToPem($n, $e) {
		$n=self::base64UrlDecode($n);
		$e=self::base64UrlDecode($e);
		//2048 bits is the smallest size still considered safe
		if(!is_string($n) || !is_string($e) || strlen(ltrim($n,"\0")) < 256 || !strlen($e)){return '';}
		$rsa=self::der(0x30,self::derInteger($n).self::derInteger($e));
		$algorithm=hex2bin('300d06092a864886f70d0101010500'); //rsaEncryption
		return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(self::der(0x30,$algorithm.self::der(0x03,"\0".$rsa))),64,"\n")."-----END PUBLIC KEY-----\n";
	}
	private static function derInteger($bytes) {
		$bytes=ltrim($bytes,"\0");
		if(!strlen($bytes) || ord($bytes[0]) > 127){$bytes="\0".$bytes;}
		return self::der(0x02,$bytes);
	}
	private static function der($tag, $bytes) {
		$len=strlen($bytes);
		if($len < 128){return chr($tag).chr($len).$bytes;}
		$size=ltrim(pack('N',$len),"\0");
		return chr($tag).chr(128+strlen($size)).$size.$bytes;
	}
}
?>
