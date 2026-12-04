<?php
/*
	fieldcrypt - field-level encryption for sensitive values (SSNs, gov ids, passport numbers...) stored in any database or file.
	Load with: loadExtras('fieldcrypt');

	Format (v1): "v1:" . base64( iv[12] . tag[16] . ciphertext )
		- AES-256-GCM (authenticated: a wrong key, a tampered value or a wrong $aad fails instead of returning garbage)
		- a fresh random IV for every value, so equal plaintexts never produce equal ciphertexts
		- AES key = sha256($key) - pass the secret from config.xml (e.g. $CONFIG['dumpgov_key']), at least 32 characters
		- $aad ("additional authenticated data") is optional but recommended: bind the value to its row (e.g. the row's id)
		  so an encrypted value copied onto another row will not decrypt. The same $aad must be passed to fieldDecrypt.

	Replaces the legacy encrypt()/decrypt() in common.php, which are a reversible byte shift, not encryption.

	Never log or echo plaintext or keys. Use fieldMask() to display a value partially.
*/
//---------- begin function fieldEncrypt
/**
* @describe encrypts a value with AES-256-GCM and returns it in the fieldcrypt v1 text format
* @param plain string - the value to encrypt. Leading/trailing whitespace is trimmed.
* @param aad string - optional additional authenticated data (e.g. the row id). Must match on decrypt.
* @param key string - the secret (at least 32 characters), usually from config.xml
* @return mixed - "v1:..." string, null when $plain is empty, false on error (see fieldCryptLastError())
* @usage
*	loadExtras('fieldcrypt');
*	$enc=fieldEncrypt($govid,$dist_id,$CONFIG['dumpgov_key']);
*/
function fieldEncrypt($plain,$aad='',$key=''){
	global $fieldCryptLastError;
	$fieldCryptLastError='';
	if(is_null($plain)){return null;}
	$plain=trim((string)$plain);
	if(!strlen($plain)){return null;}
	$aes_key=fieldCryptKey($key);
	if($aes_key===false){return false;}
	$iv=random_bytes(12);
	$tag='';
	$cipher=openssl_encrypt($plain,'aes-256-gcm',$aes_key,OPENSSL_RAW_DATA,$iv,$tag,(string)$aad,16);
	if($cipher===false){
		$fieldCryptLastError='openssl_encrypt failed: '.openssl_error_string();
		return false;
	}
	return 'v1:'.base64_encode($iv.$tag.$cipher);
}
//---------- begin function fieldDecrypt
/**
* @describe decrypts a fieldcrypt v1 value
* @param value string - the "v1:..." value
* @param aad string - the same additional authenticated data used to encrypt it
* @param key string - the same secret used to encrypt it
* @return mixed - plaintext string, null when $value is empty, false when it cannot be decrypted
*	(wrong key, wrong aad, tampered, or not a v1 value - see fieldCryptLastError())
* @usage
*	loadExtras('fieldcrypt');
*	$govid=fieldDecrypt($rec['govid_1'],$rec['dist_id'],$CONFIG['dumpgov_key']);
*/
function fieldDecrypt($value,$aad='',$key=''){
	global $fieldCryptLastError;
	$fieldCryptLastError='';
	if(is_null($value)){return null;}
	$value=trim((string)$value);
	if(!strlen($value)){return null;}
	if(substr($value,0,3)!=='v1:'){
		$fieldCryptLastError='not a fieldcrypt v1 value';
		return false;
	}
	$raw=base64_decode(substr($value,3),true);
	if($raw===false || strlen($raw) < 29){
		$fieldCryptLastError='malformed fieldcrypt value';
		return false;
	}
	$aes_key=fieldCryptKey($key);
	if($aes_key===false){return false;}
	$plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$aes_key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),(string)$aad);
	if($plain===false){
		$fieldCryptLastError='decrypt failed (wrong key, wrong aad, or tampered value)';
		return false;
	}
	return $plain;
}
//---------- begin function fieldIsEncrypted
/**
* @describe true when a value looks like a fieldcrypt v1 value (does not prove it decrypts)
* @param value string
* @return boolean
* @usage if(fieldIsEncrypted($v)){...}
*/
function fieldIsEncrypted($value){
	return is_string($value) && substr($value,0,3)==='v1:' && strlen($value) > 40;
}
//---------- begin function fieldMask
/**
* @describe masks a plaintext value for display, keeping only the last $show letters/digits.
*	Separators (anything not a letter or digit) are kept, so 111-22-3333 becomes ***-**-3333.
* @param plain string - the decrypted value
* @param show integer - how many trailing letters/digits stay visible (default 4)
* @param char string - the mask character (default *)
* @return string - '' for an empty value
* @usage echo fieldMask(fieldDecrypt($v,$id,$key));
*/
function fieldMask($plain,$show=4,$char='*'){
	if(is_null($plain) || $plain===false){return '';}
	$plain=(string)$plain;
	$total=preg_match_all('/[a-z0-9]/i',$plain);
	$keep=max(0,(int)$show);
	$seen=0;
	$out='';
	$len=strlen($plain);
	for($i=0;$i<$len;$i++){
		$c=$plain[$i];
		if(preg_match('/[a-z0-9]/i',$c)){
			$seen++;
			$out.=($seen > $total-$keep)?$c:$char;
		}
		else{
			$out.=$c;
		}
	}
	return $out;
}
//---------- begin function fieldCryptLastError
/**
* @describe returns why the last fieldEncrypt/fieldDecrypt call returned false ('' when it worked)
* @return string
* @usage if($enc===false){echo fieldCryptLastError();}
*/
function fieldCryptLastError(){
	global $fieldCryptLastError;
	return (string)$fieldCryptLastError;
}
//---------- begin function fieldCryptKey
/**
* @exclude - internal: derives the 32-byte AES key from the secret
* @param key string - the secret, at least 32 characters
* @return mixed - 32 raw bytes, or false when the secret is too short
*/
function fieldCryptKey($key){
	global $fieldCryptLastError;
	$key=trim((string)$key);
	if(strlen($key) < 32){
		$fieldCryptLastError='key is missing or shorter than 32 characters';
		return false;
	}
	return hash('sha256',$key,true);
}
?>
