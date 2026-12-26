<?php
/*
	Libraries (backend menu: ?_menu=extras).
	A site registers a css or js library at a fixed version. The code is stored in the _extras table, and
	minify_js.php/minify_css.php use it instead of the copy in wfiles (see wasqlGetExtra in wasql.php).
	Versions and files come from jsDelivr (npm packages), known vulnerabilities from OSV.dev. Only package
	names and versions are sent to them.
*/

//---------- begin function extrasToken
/**
* @describe returns this session's token for the forms on the Libraries page
* @return string
* @usage <input type="hidden" name="lib_token" value="<?=extrasToken();?>" />
*/
function extrasToken(){
	if(empty($_SESSION['extras_token'])){$_SESSION['extras_token']=bin2hex(random_bytes(16));}
	return $_SESSION['extras_token'];
}
//---------- begin function extrasTokenOk
/**
* @describe returns true if this is a POST that carries this session's token
* @return boolean
* @usage if(!extrasTokenOk()){return;}
*/
function extrasTokenOk(){
	if(($_SERVER['REQUEST_METHOD'] ?? '')!='POST' || empty($_SESSION['extras_token'])){return false;}
	return hash_equals($_SESSION['extras_token'],(string)($_POST['lib_token'] ?? ''));
}
//---------- begin function extrasManifest
/**
* @describe returns the libraries shipped with WaSQL (php/schema/extras.json)
* @return array
* @usage $libs=extrasManifest();
*/
function extrasManifest(){
	static $libs=null;
	if($libs===null){
		$libs=json_decode((string)file_get_contents(dirname(__DIR__).'/schema/extras.json'),true);
		if(!is_array($libs)){$libs=array();}
	}
	return $libs;
}
//---------- begin function extrasManifestFor
/**
* @describe returns the shipped-library entry for a package and type
* @param package string
* @param type string - js or css
* @param name string - prefer the entry with this name
* @return array - empty when there is none
* @usage $lib=extrasManifestFor('quill','js');
*/
function extrasManifestFor($package,$type,$name=''){
	$found=array();
	foreach(extrasManifest() as $lib){
		if($lib['type']!=$type || !strlen($package) || ($lib['package'] ?? '')!=$package){continue;}
		if($lib['name']==$name){return $lib;}
		if(!count($found)){$found=$lib;}
	}
	return $found;
}
//---------- begin function extrasKnown
/**
* @describe returns the libraries offered in the "known library" picker
* @return array - each has label, name, type, package and files
* @usage $known=extrasKnown();
*/
function extrasKnown(){
	$known=array();
	foreach(extrasManifest() as $lib){
		if($lib['type']=='php' || empty($lib['files'])){continue;}
		//offer jquery once, under its own name
		$name=preg_replace('/^(jquery|bootstrap)[0-9]$/','$1',$lib['name']);
		$key="{$name} ({$lib['type']})";
		$known[$key]=array(
			'label'=>$key,
			'name'=>$name,
			'type'=>$lib['type'],
			'package'=>$lib['package'],
			'files'=>implode("\n",$lib['files'])
		);
	}
	ksort($known);
	return array_values($known);
}
//---------- begin function extrasIpIsPublic
/**
* @describe returns true if an ip address is a public one (not private, loopback, link-local or reserved)
* @param ip string
* @return boolean
* @usage if(!extrasIpIsPublic($ip)){return 'no';}
*/
function extrasIpIsPublic($ip){
	$bin=@inet_pton($ip);
	if($bin===false){return false;}
	if(strlen($bin)==16){
		//only 2000::/3 is public; it leaves out loopback, link-local, unique local and ipv4-mapped
		if((ord($bin[0]) & 0xe0)!=0x20){return false;}
		//6to4, teredo and documentation ranges can point somewhere else
		if(substr($bin,0,2)=="\x20\x02" || substr($bin,0,4)=="\x20\x01\x00\x00" || substr($bin,0,4)=="\x20\x01\x0d\xb8"){return false;}
	}
	else{
		$n=ord($bin[0]);
		if($n>=224 || ($n==100 && (ord($bin[1]) & 0xc0)==64)){return false;}
	}
	return filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)!==false;
}
//---------- begin function extrasResolve
/**
* @describe checks a url and returns the public ip address to connect to
* @param url string
* @return array - host and ip, or error
* @usage $to=extrasResolve($url);
*/
function extrasResolve($url){
	$p=parse_url($url);
	if(!is_array($p) || strtolower($p['scheme'] ?? '')!='https' || empty($p['host'])){return array('error'=>'Only https addresses are allowed.');}
	if(isset($p['user']) || isset($p['pass']) || (isset($p['port']) && $p['port']!=443)){return array('error'=>'The address can not have a login or a port in it.');}
	$host=strtolower($p['host']);
	if(!preg_match('/^[a-z0-9]([a-z0-9\-\.]*[a-z0-9])?$/',$host) || filter_var($host,FILTER_VALIDATE_IP) || strpos($host,'.')===false){
		return array('error'=>'The address needs a normal host name.');
	}
	$ips=gethostbynamel($host);
	if(!is_array($ips) || !count($ips)){return array('error'=>"Could not find {$host}.");}
	foreach($ips as $ip){
		if(!extrasIpIsPublic($ip)){return array('error'=>"{$host} is a private or internal address.");}
	}
	return array('host'=>$host,'ip'=>$ips[0]);
}
//---------- begin function extrasDownload
/**
* @describe downloads one file. https only, public addresses only (checked again on every redirect), size limited
* @param url string
* @param max integer - most bytes to accept
* @return array - content and url, or error
* @usage $got=extrasDownload($url);
*/
function extrasDownload($url,$max=4000000){
	for($i=0;$i<4;$i++){
		$to=extrasResolve($url);
		if(isset($to['error'])){return $to;}
		$body='';
		$toobig=false;
		$ch=curl_init($url);
		curl_setopt_array($ch,array(
			CURLOPT_FOLLOWLOCATION=>false,
			CURLOPT_PROXY=>'',
			//connect to the address that was checked, not to a second dns answer
			CURLOPT_RESOLVE=>array("{$to['host']}:443:{$to['ip']}"),
			CURLOPT_CAINFO=>dirname(__DIR__).'/curl-ca-bundle.crt',
			CURLOPT_SSL_VERIFYPEER=>true,
			CURLOPT_SSL_VERIFYHOST=>2,
			CURLOPT_CONNECTTIMEOUT=>10,
			CURLOPT_TIMEOUT=>30,
			CURLOPT_ENCODING=>'',
			CURLOPT_USERAGENT=>'library-manager',
			CURLOPT_WRITEFUNCTION=>function($ch,$data) use (&$body,&$toobig,$max){
				if(strlen($body)+strlen($data) > $max){$toobig=true;return 0;}
				$body.=$data;
				return strlen($data);
			}
		));
		curl_exec($ch);
		$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
		$next=(string)curl_getinfo($ch,CURLINFO_REDIRECT_URL);
		$err=curl_error($ch);
		if($toobig){return array('error'=>'The file is larger than '.round($max/1000000,1).' MB.');}
		if($code>=300 && $code<400 && strlen($next)){$url=$next;continue;}
		if(strlen($err)){return array('error'=>"Download failed: {$err}");}
		if($code!=200){return array('error'=>"Download failed: the server answered {$code} for {$url}");}
		if(!strlen($body)){return array('error'=>'The file is empty.');}
		return array('content'=>$body,'url'=>$url);
	}
	return array('error'=>'Too many redirects.');
}
//---------- begin function extrasApi
/**
* @describe calls several jsDelivr/OSV addresses at once and returns the decoded answers
* @param calls array - key => array(url, json body to post or null)
* @return array - key => decoded array, or null when the call failed
* @usage $rtn=extrasApi(array('a'=>array('https://api.osv.dev/v1/query',$json)));
*/
function extrasApi($calls){
	$rtn=array();
	foreach(array_chunk($calls,10,true) as $chunk){
		$mh=curl_multi_init();
		$handles=array();
		foreach($chunk as $key=>$call){
			$ch=curl_init($call[0]);
			curl_setopt_array($ch,array(
				CURLOPT_RETURNTRANSFER=>true,
				CURLOPT_CAINFO=>dirname(__DIR__).'/curl-ca-bundle.crt',
				CURLOPT_SSL_VERIFYPEER=>true,
				CURLOPT_SSL_VERIFYHOST=>2,
				CURLOPT_CONNECTTIMEOUT=>8,
				CURLOPT_TIMEOUT=>20,
				CURLOPT_ENCODING=>'',
				CURLOPT_USERAGENT=>'library-manager'
			));
			if(isset($call[1])){
				curl_setopt($ch,CURLOPT_POSTFIELDS,$call[1]);
				curl_setopt($ch,CURLOPT_HTTPHEADER,array('Content-Type: application/json'));
			}
			curl_multi_add_handle($mh,$ch);
			$handles[$key]=$ch;
		}
		do{
			$status=curl_multi_exec($mh,$running);
			if($running){curl_multi_select($mh,1);}
		}while($running && $status==CURLM_OK);
		foreach($handles as $key=>$ch){
			$json=json_decode((string)curl_multi_getcontent($ch),true);
			$rtn[$key]=((int)curl_getinfo($ch,CURLINFO_HTTP_CODE)==200 && is_array($json))?$json:null;
			curl_multi_remove_handle($mh,$ch);
		}
		curl_multi_close($mh);
	}
	return $rtn;
}
//---------- begin function extrasNpmUrl
/**
* @describe returns the jsDelivr api address for a package
* @param package string
* @param tail string - what comes after the package name
* @return string
* @usage $url=extrasNpmUrl('quill','/resolved?specifier=latest');
*/
function extrasNpmUrl($package,$tail){
	return "https://data.jsdelivr.com/v1/packages/npm/{$package}{$tail}";
}
//---------- begin function extrasCheck
/**
* @describe looks up the newest version and the known vulnerabilities of each library
* @param libs array - key => array with package, version and type (js, css or php)
* @return array - key => array with latest (newest finished version, never a beta), same (newest one that should work
*	without code changes: same major version and, for php, this php version), vulns (array) and error
* @usage $results=extrasCheck(array('q'=>array('package'=>'quill','version'=>'1.3.6','type'=>'js')));
*/
function extrasCheck($libs){
	$calls=array();
	$keys=array();
	foreach($libs as $k=>$lib){
		$package=(string)($lib['package'] ?? '');
		$version=(string)($lib['version'] ?? '');
		if(!strlen($package)){continue;}
		$php=$lib['type']=='php';
		//stay on the line that still has a browser build (codemirror 5)
		$known=extrasManifestFor($package,$lib['type']);
		$track=(isset($known['track']) && (int)$version==(int)$known['track'])?$known['track']:'latest';
		$keys[$k]=array("l:{$php}:{$package}:{$track}","v:{$php}:{$package}:{$version}","s:{$package}:{$version}");
		$calls[$keys[$k][0]]=$php?array("https://repo.packagist.org/p2/{$package}.json",null):array(extrasNpmUrl($package,"/resolved?specifier={$track}"),null);
		if(strlen($version)){
			if(!$php){$calls[$keys[$k][2]]=array(extrasNpmUrl($package,'/resolved?specifier='.rawurlencode("^{$version}")),null);}
			$calls[$keys[$k][1]]=array('https://api.osv.dev/v1/query',json_encode(array(
				'package'=>array('name'=>$package,'ecosystem'=>$php?'Packagist':'npm'),
				'version'=>$version
			)));
		}
	}
	$answers=extrasApi($calls);
	//a few packages publish a beta as their newest. Ask those again for finished versions only
	$again=array();
	foreach($keys as $k=>$key){
		if($libs[$k]['type']!='php' && extrasIsBeta((string)($answers[$key[0]]['version'] ?? ''))){$again[$key[0]]=array(extrasNpmUrl($libs[$k]['package'],'/resolved?specifier=*'),null);}
	}
	foreach(extrasApi($again) as $key=>$answer){
		$answers[$key]=(is_array($answer) && !extrasIsBeta((string)($answer['version'] ?? '')))?$answer:array('version'=>'','found'=>1);
	}
	$rtn=array();
	foreach($libs as $k=>$lib){
		$rtn[$k]=array('latest'=>'','same'=>'','vulns'=>array(),'error'=>'');
		if(!isset($keys[$k])){
			$rtn[$k]['error']='No package name, so there is nothing to look up';
			continue;
		}
		$latest=$answers[$keys[$k][0]] ?? null;
		if($lib['type']=='php'){$rtn[$k]=array_merge($rtn[$k],extrasPhpVersions($latest['packages'][$lib['package']] ?? array(),(string)($lib['version'] ?? '')));}
		else{
			$rtn[$k]['latest']=(string)($latest['version'] ?? '');
			//the package exists but has only betas, so there is nothing newer to offer
			if(!empty($latest['found'])){$rtn[$k]['latest']=(string)($lib['version'] ?? '');}
			$rtn[$k]['same']=(string)($answers[$keys[$k][2]]['version'] ?? '');
			if(extrasIsBeta($rtn[$k]['same'])){$rtn[$k]['same']='';}
		}
		//OSV answers "nothing found" for a package that does not exist, so the package has to be found first
		if(!strlen($rtn[$k]['latest'])){
			$rtn[$k]['error']='Could not look up this package';
			continue;
		}
		if(!strlen((string)($lib['version'] ?? ''))){
			$rtn[$k]['error']='The version of this copy is not known';
			continue;
		}
		$osv=$answers[$keys[$k][1]] ?? null;
		if(!is_array($osv) || !empty($osv['next_page_token'])){
			$rtn[$k]['error']='Could not check for vulnerabilities';
		}
		foreach((array)($osv['vulns'] ?? array()) as $vuln){
			if(!empty($vuln['withdrawn'])){continue;}
			$rtn[$k]['vulns'][]=array(
				'id'=>(string)$vuln['id'],
				'severity'=>strtolower((string)($vuln['database_specific']['severity'] ?? '')),
				'summary'=>substr((string)($vuln['summary'] ?? $vuln['id']),0,200)
			);
		}
	}
	return $rtn;
}
//---------- begin function extrasIsBeta
/**
* @describe returns true for versions that are not finished: alpha, beta, rc, dev
* @param version string
* @return boolean
* @usage if(extrasIsBeta('2.0.0-beta-1')){return;}
*/
function extrasIsBeta($version){
	return preg_match('/[a-z\-]/i',preg_replace('/\+.*$/','',ltrim($version,'v')))==1;
}
//---------- begin function extrasPhpVersions
/**
* @describe picks the versions to offer from a Packagist answer
* @param list array - versions of one package, newest first. Each one leaves out what is the same as in the one before
* @param version string - the version in use
* @return array - latest and same, blank when there is none
* @usage $v=extrasPhpVersions($json['packages'][$package],'4.1.1');
*/
function extrasPhpVersions($list,$version){
	$rtn=array('latest'=>'','same'=>'');
	$require=array();
	$rule='';
	foreach($list as $rec){
		if(isset($rec['require'])){$require=is_array($rec['require'])?$rec['require']:array();}
		$v=ltrim((string)($rec['version'] ?? ''),'v');
		if(!strlen($v) || extrasIsBeta($v)){continue;}
		if(!strlen($rtn['latest']) || version_compare($v,$rtn['latest'],'>')){$rtn['latest']=$v;}
		if((int)$v==(int)$version && (!strlen($rtn['same']) || version_compare($v,$rtn['same'],'>'))){
			$rtn['same']=$v;
			$rule=(string)($require['php'] ?? '');
		}
	}
	//only the newest counts: older ones often claim to work on php versions that came out later
	if(strlen($rtn['same']) && !extrasPhpFits($rule)){$rtn['same']='';}
	return $rtn;
}
//---------- begin function extrasPhpFits
/**
* @describe returns true if a composer php requirement allows a php version. Anything it can't read counts as no
* @param rule string - such as >=5.6.3,<8.0 or ^7.4 || ^8.0
* @param php string - defaults to the php version that is running
* @return boolean
* @usage if(extrasPhpFits('^8.0')){return;}
*/
function extrasPhpFits($rule,$php=PHP_VERSION){
	if(!strlen(trim($rule)) || trim($rule)=='*'){return true;}
	$php=preg_replace('/[^0-9\.].*$/','',$php);
	foreach(preg_split('/\s*\|\|?\s*/',trim($rule)) as $option){
		$option=preg_replace('/([<>=!~\^])\s+/','$1',$option);
		$fits=true;
		foreach(preg_split('/[\s,]+/',$option) as $part){
			if(!preg_match('/^(>=|<=|<|>|!=|=|\^|~)?v?([0-9]+(?:\.[0-9]+)*)(\.\*)?$/',$part,$m)){$fits=false;break;}
			$nums=explode('.',$m[2]);
			if($m[1]=='^' || $m[1]=='~' || isset($m[3])){
				//^7.4 allows 7.x, ~7.4 allows 7.x, ~7.4.1 and 7.4.* allow 7.4.x
				$keep=$m[1]=='^'?1:(isset($m[3])?count($nums):max(1,count($nums)-1));
				$top=array_slice($nums,0,$keep);
				$top[$keep-1]++;
				$fits=version_compare($php,$m[2],'>=') && version_compare($php,implode('.',$top),'<');
			}
			elseif($m[1]=='' || $m[1]=='='){$fits=strpos($php.'.',$m[2].'.')===0;}
			else{$fits=version_compare($php,$m[2],$m[1]);}
			if(!$fits){break;}
		}
		if($fits){return true;}
	}
	return false;
}
//---------- begin function extrasStatus
/**
* @describe turns check results into a status for the lists
* @param version string
* @param latest string
* @param vulns array
* @param error string
* @param checked boolean - false when it was never checked
* @param same string - newest version in the same major line, when it is known
* @return array - status (vulnerable, unknown, update, ok), label and class
* @usage $s=extrasStatus('1.0','1.1',array(),'',true);
*/
function extrasStatus($version,$latest,$vulns,$error,$checked,$same=null){
	$n=count($vulns);
	if($n){return array('status'=>'vulnerable','label'=>$n==1?'1 known vulnerability':"{$n} known vulnerabilities",'class'=>'is-danger');}
	if(!$checked){return array('status'=>'unknown','label'=>'Not checked yet','class'=>'is-light');}
	if(strlen($error)){return array('status'=>'unknown','label'=>"Can't check",'class'=>'is-light');}
	if($same!==null && version_compare($latest,$version,'>') && !version_compare($same,$version,'>')){
		return array('status'=>'major','label'=>'New major version','class'=>'is-light');
	}
	if(version_compare($latest,$version,'>')){return array('status'=>'update','label'=>'Update available','class'=>'is-warning');}
	return array('status'=>'ok','label'=>'OK','class'=>'is-success');
}
//---------- begin function extrasRows
/**
* @describe adds what the list views need (escaped text, status, buttons) to library records
* @param recs array - with name, type, package, version, latest, vulns, error, checked
* @return array
* @usage $rows=extrasRows($recs);
*/
function extrasRows($recs){
	foreach($recs as $i=>$rec){
		$s=extrasStatus($rec['version'],$rec['latest'],$rec['vulns'],$rec['error'],$rec['checked'],$rec['same'] ?? null);
		$recs[$i]=array_merge($rec,$s);
		$recs[$i]['note']=$rec['error'];
		$list=array();
		foreach($rec['vulns'] as $vuln){
			$list[]='<li><a href="https://osv.dev/vulnerability/'.encodeURL($vuln['id']).'" target="_blank" rel="noopener">'.encodeHtml($vuln['id']).'</a> '.encodeHtml($vuln['severity']).': '.encodeHtml($vuln['summary']).'</li>';
		}
		$recs[$i]['vuln_html']=implode('',$list);
		foreach(array('name','type','package','version','latest','note','source','offer','offer_note','action_note') as $f){
			$recs[$i][$f]=encodeHtml((string)($rec[$f] ?? $recs[$i][$f] ?? ''));
		}
	}
	return $recs;
}
//---------- begin function extrasRegistered
/**
* @describe returns the libraries this site registered, ready for the list view
* @return array
* @usage $rows=extrasRegistered();
*/
function extrasRegistered(){
	$recs=getDBRecords(array('-table'=>'_extras','-fields'=>'_id,name,etype,package,version,source_url,content_size,active,latest_version,vulns,check_error,checked_date','-order'=>'name,etype,_id desc','-nocache'=>1));
	if(!is_array($recs)){return array();}
	$old=array();
	foreach($recs as $rec){
		if($rec['active']!=1){$old["{$rec['etype']}:{$rec['name']}"]=$rec;}
	}
	$rows=array();
	foreach($recs as $rec){
		if($rec['active']!=1){continue;}
		$key="{$rec['etype']}:{$rec['name']}";
		$latest=(string)$rec['latest_version'];
		$vulns=json_decode((string)$rec['vulns'],true);
		$row=array(
			'id'=>(int)$rec['_id'],
			'name'=>$rec['name'],
			'type'=>$rec['etype'],
			'package'=>$rec['package'],
			'version'=>(string)$rec['version'],
			'latest'=>$latest,
			'vulns'=>is_array($vulns)?$vulns:array(),
			'error'=>(string)$rec['check_error'],
			'checked'=>strlen((string)$rec['checked_date'])>0,
			'source'=>strlen((string)$rec['source_url'])?$rec['source_url']:$rec['package'],
			'size'=>round($rec['content_size']/1024).' KB',
			'can_update'=>(strlen((string)$rec['package']) && strlen($latest) && version_compare($latest,(string)$rec['version'],'>'))?1:0,
			'can_rollback'=>isset($old[$key])?1:0,
			'old_version'=>encodeHtml((string)($old[$key]['version'] ?? '')),
			'confirm'=>'Update to the newest version?'
		);
		if((int)$latest!=(int)$rec['version']){
			$row['confirm']='This is a new major version, so pages that use it may need changes. Update? You can roll back.';
		}
		$rows[]=$row;
	}
	return extrasRows($rows);
}
//---------- begin function extrasShippedFile
/**
* @describe returns the cache file for the shipped-library check (the answers are the same for every site here)
* @return string
* @usage $file=extrasShippedFile();
*/
function extrasShippedFile(){
	return dirname(__DIR__).'/temp/extras_shipped.json';
}
//---------- begin function extrasShippedChecks
/**
* @describe returns the saved check results of the shipped libraries
* @return array - empty when there are none for the current extras.json
* @usage $checks=extrasShippedChecks();
*/
function extrasShippedChecks(){
	$saved=is_file(extrasShippedFile())?json_decode((string)file_get_contents(extrasShippedFile()),true):null;
	if(!is_array($saved) || ($saved['manifest'] ?? '')!=sha1('2'.json_encode(extrasManifest()))){return array();}
	return $saved;
}
//---------- begin function extrasShipped
/**
* @describe returns the libraries shipped with WaSQL that are still on this server, ready for the list view
* @return array
* @usage $rows=extrasShipped();
*/
function extrasShipped(){
	$saved=extrasShippedChecks();
	$rows=array();
	foreach(extrasManifest() as $i=>$lib){
		if(!strlen(extrasShippedPath($lib['name'],$lib['type']))){continue;}
		$check=$saved['results'][$i] ?? null;
		//holes WaSQL fixed in its own copy; the version number alone can't show that
		$patched=$lib['patched'] ?? array();
		if(count($patched) && isset($check['vulns'])){
			$check['vulns']=array_values(array_filter($check['vulns'],function($vuln) use ($patched){return !in_array($vuln['id'],$patched);}));
		}
		$offer=extrasOffer((string)($lib['version'] ?? ''),(string)($check['same'] ?? ''),(string)($check['latest'] ?? ''));
		//copies with our own changes or security fixes can't be swapped for the published file
		$custom=!empty($lib['custom']) || count($patched);
		if(isset($lib['use_instead'])){$offer=array('version'=>'','major'=>false);}
		//js and css of one library belong together
		$pair=count(array_filter(extrasManifest(),function($other) use ($lib){return $other['name']==$lib['name'] && $other['type']!=$lib['type'];}))?' Do the same on the '.($lib['type']=='js'?'CSS':'JavaScript').' tab, so both match.':'';
		$rows[]=array(
			'name'=>$lib['name'],
			'type'=>$lib['type'],
			'package'=>$lib['package'] ?? '',
			'version'=>$lib['version'] ?? '',
			'latest'=>$check['latest'] ?? '',
			'same'=>$check['same'] ?? '',
			'manifest_id'=>$i,
			'offer'=>$offer['version'],
			'offer_note'=>($offer['major'] || $offer['version']==($check['latest'] ?? ''))?'':"{$offer['version']} is the newest that should fit",
			'can_install'=>strlen($offer['version']) && $lib['type']!='php' && !$custom?1:0,
			'can_prompt'=>strlen($offer['version']) && $lib['type']=='php'?1:0,
			'action_note'=>isset($lib['use_instead'])?"Use {$lib['use_instead']} instead":(strlen($offer['version']) && $custom?($offer['major']?"Newest ".(int)$lib['version'].".x. Version ".(int)$offer['version']." would need code changes":'WaSQL has its own fixes in this copy, so it is updated with WaSQL'):''),
			'confirm'=>$offer['major']
				?"Version {$offer['version']} is a new major version, so pages on this site that use {$lib['name']} may need changes. Use it on this site? Remove puts the shipped copy back.{$pair}"
				:"Use {$lib['name']} {$offer['version']} on this site instead of the shipped copy? Other sites do not change. Remove puts the shipped copy back.{$pair}",
			'prompt'=>$lib['type']=='php'?extrasUpdatePrompt($lib,$offer):'',
			'vulns'=>$check['vulns'] ?? array(),
			'error'=>$check['error'] ?? '',
			'checked'=>is_array($check),
			'retire'=>($lib['action'] ?? '')=='retire'?'Being removed from WaSQL':''
		);
	}
	return extrasRows($rows);
}
//---------- begin function extrasOffer
/**
* @describe picks the version to offer for a shipped library: the newest in the same major line, else the newest one
* @param version string - the shipped version
* @param same string
* @param latest string
* @return array - version (blank when there is nothing newer) and major (true when it is a new major version)
* @usage $offer=extrasOffer('5.9.2','5.16.0','7.9.0');
*/
function extrasOffer($version,$same,$latest){
	if(strlen($version) && strlen($same) && version_compare($same,$version,'>')){return array('version'=>$same,'major'=>false);}
	if(strlen($version) && strlen($latest) && version_compare($latest,$version,'>')){return array('version'=>$latest,'major'=>true);}
	return array('version'=>'','major'=>false);
}
//---------- begin function extrasUpdatePrompt
/**
* @describe returns the text to paste into Claude Code to update a shipped php library. These are part of WaSQL, are
*	shared by every site and hold fixes for newer php versions, so replacing the files on a server would break them
* @param lib array - entry of extras.json
* @param offer array - from extrasOffer
* @return string
* @usage $text=extrasUpdatePrompt($lib,$offer);
*/
function extrasUpdatePrompt($lib,$offer){
	$name=preg_replace('/ .*$/','',$lib['name']);
	$text="work on wasql. Update the shipped PHP library php/extras/{$name} ({$lib['package']}) from {$lib['version']} to {$offer['version']}.";
	$text.=" First compare our copy with the published {$lib['version']} and list our own edits. Keep the ones the new version still needs.";
	if($offer['major']){$text.=" This is a new major version: list what changed that affects php/extras/{$name}.php and the sites that use it, and ask me before you replace anything.";}
	$text.=" Check it on PHP ".PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.", test the functions that use it before and after, and update php/schema/extras.json. Do not commit.";
	return $text;
}
//---------- begin function extrasShippedPath
/**
* @describe returns the path of a library shipped with WaSQL, found the same way the minify scripts do
* @param name string
* @param type string - js, css or php
* @return string - blank if it is not there
* @usage $file=extrasShippedPath('bootstrap','css');
*/
function extrasShippedPath($name,$type){
	$root=dirname(__DIR__,2);
	if($type=='php'){
		$name=preg_replace('/ .*$/','',$name);
		return file_exists("{$root}/php/extras/{$name}")?"{$root}/php/extras/{$name}":'';
	}
	foreach(array("{$name}.{$type}","{$name}/{$name}.{$type}","{$name}.min.{$type}") as $file){
		if(is_file("{$root}/wfiles/{$type}/extras/{$file}")){return "{$root}/wfiles/{$type}/extras/{$file}";}
	}
	return '';
}
//---------- begin function extrasCheckAll
/**
* @describe checks the registered and the shipped libraries and saves the results
* @param force boolean - check now, even when the last results are less than a day old
* @return void
* @usage extrasCheckAll(true);
*/
function extrasCheckAll($force=false){
	$old=time()-86400;
	$recs=getDBRecords(array('-table'=>'_extras','active'=>1,'-fields'=>'_id,etype,package,version,checked_date','-nocache'=>1));
	$libs=array();
	foreach((array)$recs as $rec){
		if(!isset($rec['_id'])){continue;}
		if(!$force && strlen((string)$rec['checked_date']) && strtotime($rec['checked_date'])>$old){continue;}
		$libs[$rec['_id']]=array('package'=>$rec['package'],'version'=>$rec['version'],'type'=>$rec['etype']);
	}
	foreach(extrasCheck($libs) as $id=>$check){extrasSaveCheck($id,$check);}
	$saved=extrasShippedChecks();
	if($force || ($saved['time'] ?? 0)<$old){
		file_put_contents(extrasShippedFile(),json_encode(array(
			'time'=>time(),
			'manifest'=>sha1('2'.json_encode(extrasManifest())),
			'results'=>extrasCheck(extrasManifest())
		)),LOCK_EX);
	}
}
//---------- begin function extrasSaveCheck
/**
* @describe saves one check result on an _extras row. When the lookup failed, what was known before stays
* @param id integer
* @param check array - from extrasCheck
* @return void
* @usage extrasSaveCheck(5,$check);
*/
function extrasSaveCheck($id,$check){
	$opts=array('-table'=>'_extras','-where'=>'_id='.(int)$id,'check_error'=>$check['error'],'checked_date'=>date('Y-m-d H:i:s'));
	if(strlen($check['latest'])){$opts['latest_version']=$check['latest'];}
	if(!strlen($check['error'])){$opts['vulns']=json_encode($check['vulns']);}
	editDBRecord($opts);
}
//---------- begin function extrasInput
/**
* @describe checks the register form
* @param req array - $_REQUEST
* @return array - name, type, package, version, files (array), url, or error
* @usage $in=extrasInput($_REQUEST);
*/
function extrasInput($req){
	$in=array('files'=>array());
	foreach(array('name','type','package','version','url') as $f){$in[$f]=trim((string)($req["lib_{$f}"] ?? ''));}
	$in['name']=strtolower($in['name']);
	if(!in_array($in['type'],array('js','css'),true)){return array('error'=>'Choose js or css.');}
	if(!preg_match('/^[a-z0-9][a-z0-9_\.\-]{0,99}$/',$in['name'])){return array('error'=>'The name can have letters, numbers, dots, dashes and underscores.');}
	if(preg_match('/^(wacss.*|wasql.*|admin|html5|common|event|form)$/',$in['name'])){return array('error'=>"{$in['name']} is part of WaSQL. Choose another name.");}
	if(strlen($in['url'])){
		if(strlen($in['url'])>500){return array('error'=>'The address is too long.');}
		return $in;
	}
	if(!preg_match('/^(@[a-z0-9\-_\.]+\/)?[a-z0-9\-_\.]{1,100}$/i',$in['package']) || strpos($in['package'],'..')!==false){return array('error'=>'Enter a package name or an https address.');}
	if(strlen($in['version']) && !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+([\-\+][a-z0-9\.\-]+)?$/i',$in['version'])){return array('error'=>'Enter a full version, such as 2.0.3.');}
	foreach(preg_split('/[\r\n]+/',(string)($req['lib_files'] ?? '')) as $file){
		$file=ltrim(trim($file),'/');
		if(!strlen($file)){continue;}
		if(!preg_match('/^[a-z0-9_@\.\-\/]+$/i',$file) || strpos($file,'..')!==false || !preg_match('/\.'.$in['type'].'$/i',$file)){
			return array('error'=>"{$file} is not a .{$in['type']} file of the package.");
		}
		$in['files'][]=$file;
	}
	if(count($in['files'])>40){return array('error'=>'That is more than 40 files.');}
	return $in;
}
//---------- begin function extrasFetchLibrary
/**
* @describe downloads a library and returns the code to store
* @param in array - from extrasInput
* @return array - content, sha256, version, notes (array), or error
* @usage $lib=extrasFetchLibrary($in);
*/
function extrasFetchLibrary($in){
	$notes=array();
	$parts=array();
	if(strlen($in['url'])){$sources=array($in['url']=>'');}
	else{
		$answer=extrasApi(array('files'=>array(extrasNpmUrl($in['package'],"@{$in['version']}?structure=flat"),null)));
		if(!isset($answer['files']['files'])){return array('error'=>"Could not find {$in['package']} {$in['version']}.");}
		$hashes=array();
		foreach($answer['files']['files'] as $file){$hashes[ltrim($file['name'],'/')]=(string)$file['hash'];}
		$sources=array();
		foreach($in['files'] as $file){
			$sources["https://cdn.jsdelivr.net/npm/{$in['package']}@{$in['version']}/{$file}"]=$hashes[$file] ?? '';
			if(!isset($hashes[$file])){$notes[]="{$file} is not in the published package, so its hash could not be compared.";}
		}
	}
	foreach($sources as $url=>$hash){
		$got=extrasDownload($url);
		if(isset($got['error'])){return $got;}
		if(strlen($hash) && !hash_equals($hash,base64_encode(hash('sha256',$got['content'],true)))){
			return array('error'=>'The downloaded file does not match the published one: '.basename($url));
		}
		$code=preg_replace('/^\xEF\xBB\xBF/','',$got['content']);
		if(!mb_check_encoding($code,'UTF-8')){return array('error'=>basename($url).' is not a text file.');}
		if(preg_match('/^\s*<(\!doctype|html|\?xml|head|body)/i',$code)){return array('error'=>basename($url).' is a web page, not a library.');}
		if($in['type']=='js'){
			if(extrasIsModule($code)){return array('error'=>basename($url).' is an ES module, which can not be bundled. Choose the browser (often called umd or iife) file.');}
			if(extrasIsNode($code)){return array('error'=>basename($url).' is made for Node.js and does not run in a browser. Choose another file.');}
			//a file that does not end in a semicolon must not run into the next one
			$code=rtrim($code)."\n;";
		}
		else{
			$css=extrasInlineCss($code,$got['url']);
			if(isset($css['error'])){return $css;}
			$code=$css['content'];
			$notes=array_merge($notes,$css['notes']);
		}
		$parts[]=$code;
	}
	$content=implode("\n",$parts)."\n";
	if(strlen($content)>6000000){return array('error'=>'The library is larger than 6 MB.');}
	return array('content'=>$content,'sha256'=>hash('sha256',$content),'version'=>$in['version'],'notes'=>array_values(array_unique($notes)));
}
//---------- begin function extrasIsModule
/**
* @describe returns true if javascript has import or export statements at its start or end. One of those stops
*	the whole bundle from running
* @param code string
* @return boolean
* @usage if(extrasIsModule($js)){return;}
*/
function extrasIsModule($code){
	$code=preg_replace('/^\s*(\/\*.*?\*\/\s*|\/\/[^\n]*\n\s*)*/s','',$code);
	return preg_match('/^import\s*([\w\{\*"\'])/',substr($code,0,200))===1
		|| preg_match('/(^|[;\}\n])\s*export\s*(\{|\*|default\b|const\b|let\b|var\b|function\b|class\b)/',substr($code,0,3000)."\n".substr($code,-3000))===1
		//a long export list at the end
		|| preg_match('/(^|[;\}\n])\s*export\s*\{[^\{\}]*\}\s*;?\s*(\/\/[^\n]*\s*)*$/',substr($code,-100000))===1;
}
//---------- begin function extrasIsNode
/**
* @describe returns true if javascript uses module.exports or require without checking that they exist. That is an
*	error in a browser and stops the rest of the bundle
* @param code string
* @return boolean
* @usage if(extrasIsNode($js)){return;}
*/
function extrasIsNode($code){
	return preg_match('/\bmodule\.exports\s*=|(^|[;\n=\s])require\(["\']/',$code)===1
		&& preg_match('/typeof\s*\(?\s*(module|exports|define|require)\b|\b__webpack_require__\b/',$code)!==1;
}
//---------- begin function extrasInlineCss
/**
* @describe puts the fonts and images a stylesheet loads by relative path inside it, since the path is wrong once
*	the css is bundled
* @param css string
* @param base string - address the css came from
* @return array - content and notes, or error
* @usage $css=extrasInlineCss($css,$url);
*/
function extrasInlineCss($css,$base){
	$notes=array();
	$error='';
	$files=array();
	$total=0;
	$types=array('woff2'=>'font/woff2','woff'=>'font/woff','ttf'=>'font/ttf','otf'=>'font/otf','eot'=>'application/vnd.ms-fontobject','svg'=>'image/svg+xml','png'=>'image/png','gif'=>'image/gif','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','webp'=>'image/webp','cur'=>'image/x-icon');
	if(preg_match('/@import\s/i',$css)){$notes[]='It loads another stylesheet with @import. Browsers ignore that inside a bundle.';}
	$hasWoff=preg_match('/url\([^\)]*\.woff2?\b/i',$css)===1;
	$dir=preg_replace('/[^\/]*$/','',preg_replace('/[\?\#].*$/','',$base));
	$css=preg_replace_callback('/url\(\s*(["\']?)([^"\'\)]+)\1\s*\)/i',function($m) use (&$notes,&$error,&$files,&$total,$types,$hasWoff,$dir){
		$ref=trim($m[2]);
		if(strlen($error) || preg_match('/^(data:|#)/i',$ref)){return $m[0];}
		if(preg_match('/^([a-z][a-z0-9\+\.\-]*:|\/\/)/i',$ref)){
			$notes[]='It loads files from another site: '.substr($ref,0,100);
			return $m[0];
		}
		$path=preg_replace('/[\?\#].*$/','',$ref);
		$ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
		if(!isset($types[$ext])){
			$error="It needs a file that can not be stored: {$path}";
			return $m[0];
		}
		//older font formats are never used by browsers that can read woff
		if($hasWoff && (in_array($ext,array('eot','ttf','otf')) || ($ext=='svg' && preg_match('/svg[\?\#]/i',$ref)))){return 'url("data:,")';}
		if(!isset($files[$path])){
			$url=$path[0]=='/'?preg_replace('/^(https:\/\/[^\/]+).*$/i','$1',$dir).$path:$dir.$path;
			$got=extrasDownload($url,1500000);
			if(isset($got['error'])){
				$error=basename($path).': '.$got['error'];
				return $m[0];
			}
			$total+=strlen($got['content']);
			if($total>3000000){
				$error='The fonts and images it loads are larger than 3 MB.';
				return $m[0];
			}
			$files[$path]="data:{$types[$ext]};base64,".base64_encode($got['content']);
		}
		return 'url("'.$files[$path].'")';
	},$css);
	if($css===null){return array('error'=>'The stylesheet could not be read.');}
	if(strlen($error)){return array('error'=>$error);}
	if(count($files)){$notes[]=count($files).' fonts or images were stored inside the stylesheet.';}
	return array('content'=>$css,'notes'=>$notes);
}
//---------- begin function extrasParseLink
/**
* @describe reads a pasted link. A jsDelivr, unpkg or npm link names a package, so it can be checked for updates
* @param link string
* @return array - lib_package, lib_version and lib_files, or lib_url for any other address
* @usage $req=extrasParseLink('https://unpkg.com/quill@2.0.2/dist/quill.js');
*/
function extrasParseLink($link){
	$path=preg_replace('/[\?\#].*$/','',$link);
	$package='((?:@[a-z0-9\-_\.]+\/)?[a-z0-9\-_\.]+)';
	if(preg_match('/^https?:\/\/(?:www\.)?npmjs\.com\/package\/'.$package.'(?:\/v\/([0-9][^\/]*))?\/?$/i',$path,$m)){
		return array('lib_package'=>$m[1],'lib_version'=>$m[2] ?? '','lib_files'=>'');
	}
	if(preg_match('/^https?:\/\/(?:cdn\.jsdelivr\.net\/npm|unpkg\.com)\/'.$package.'(?:@([^\/]+))?(?:\/(.+))?$/i',$path,$m)){
		$version=$m[2] ?? '';
		$full=preg_match('/^[0-9]+\.[0-9]+\.[0-9]+/',$version)===1;
		//a link can say just @2 or @latest; the newest version is used then
		return array('lib_package'=>$m[1],'lib_version'=>$full?$version:'','lib_files'=>$m[3] ?? '');
	}
	return array('lib_url'=>$link);
}
//---------- begin function extrasNameFor
/**
* @describe suggests the name to use in pages for a package or link
* @param package string
* @param url string
* @return string
* @usage $name=extrasNameFor('chart.js','');
*/
function extrasNameFor($package,$url=''){
	$name=strlen($package)?preg_replace('/^@[^\/]+\//','',$package):basename((string)parse_url($url,PHP_URL_PATH));
	$name=preg_replace('/(\.min)?\.(js|css)$/','',strtolower($name));
	$name=trim(preg_replace('/[^a-z0-9_\.\-]+/','-',$name),'-._');
	return strlen($name)?substr($name,0,100):'library';
}
//---------- begin function extrasSearch
/**
* @describe finds libraries for the words typed in the search box
* @param req array - $_REQUEST: lib_query, lib_type, and lib_known when one was picked from the common list
* @return array - lookup (values to pass to extrasLookup when there is only one answer), or error and results
* @usage $search=extrasSearch($_REQUEST);
*/
function extrasSearch($req){
	$query=trim(substr((string)($req['lib_query'] ?? ''),0,500));
	$type=($req['lib_type'] ?? '')=='css'?'css':'js';
	$picked=(string)($req['lib_known'] ?? '');
	$rtn=array('error'=>'','query'=>$query,'type'=>$type,'results'=>array());
	//"signature pad" also finds signature_pad and signature-pad
	$plain=function($text){return preg_replace('/[^a-z0-9]+/','',strtolower($text));};
	$words=$plain($query);
	foreach(extrasKnown() as $lib){
		if($lib['type']!=$type){continue;}
		if($lib['name']===$picked){
			return array('lookup'=>array('lib_type'=>$type,'lib_name'=>$lib['name'],'lib_package'=>$lib['package'],'lib_files'=>$lib['files']));
		}
		if(strlen($words) && (strpos($plain($lib['name']),$words)!==false || strpos($plain($lib['package']),$words)!==false)){
			$rtn['results'][$lib['package']]=array('package'=>$lib['package'],'name'=>$lib['name'],'version'=>'','about'=>'','known'=>1);
		}
	}
	if(!strlen($query)){
		$rtn['error']='Type the name of a library, or what it does.';
		return $rtn;
	}
	if(preg_match('/^https?:\/\//i',$query)){return array('lookup'=>array('lib_type'=>$type)+extrasParseLink($query));}
	$answer=extrasApi(array('s'=>array('https://registry.npmjs.org/-/v1/search?size=25&text='.rawurlencode(substr($query,0,100)),null)));
	if(!isset($answer['s']['objects'])){
		if(!count($rtn['results'])){$rtn['error']='The search is not answering right now. Try again in a minute.';}
	}
	$found=array();
	$last=array();
	foreach((array)($answer['s']['objects'] ?? array()) as $object){
		$package=(string)$object['package']['name'];
		$result=array(
			'package'=>$package,
			'name'=>extrasNameFor($package),
			'version'=>(string)$object['package']['version'],
			'about'=>substr((string)($object['package']['description'] ?? ''),0,200),
			'known'=>0,
			'exact'=>$plain($package)==$words?1:0,
			'downloads'=>(int)($object['downloads']['weekly'] ?? 0)
		);
		if(isset($rtn['results'][$package])){
			$rtn['results'][$package]['version']=$result['version'];
			$rtn['results'][$package]['about']=$result['about'];
			continue;
		}
		if(strpos($package,'@types/')===0){continue;}
		//add-ons for react, vue and the like do not work as a plain script, so they go last
		if(preg_match('/(react|vue|angular|svelte|solid|(^|[\/\-])ng[x\-])/i',$package) && !preg_match('/react|vue|angular|svelte|solid|ng/i',$query)){$last[$package]=$result;}
		else{$found[$package]=$result;}
	}
	//the ones most people use first
	$popular=function($a,$b){return array($b['exact'],$b['downloads'])<=>array($a['exact'],$a['downloads']);};
	uasort($found,$popular);
	uasort($last,$popular);
	$rtn['results']=array_values(array_slice($rtn['results']+$found+$last,0,8));
	if(!count($rtn['results']) && !strlen($rtn['error'])){$rtn['error']="Nothing found for \"{$query}\". Try fewer words, or paste a link to the file.";}
	return $rtn;
}
//---------- begin function extrasPackageFiles
/**
* @describe returns the js or css files in a package, the ones made for a browser first
* @param package string
* @param version string
* @param type string - js or css
* @return array - file paths
* @usage $files=extrasPackageFiles('quill','2.0.2','js');
*/
function extrasPackageFiles($package,$version,$type){
	$answer=extrasApi(array('f'=>array(extrasNpmUrl($package,"@{$version}?structure=flat"),null)));
	$files=array();
	foreach((array)($answer['f']['files'] ?? array()) as $file){
		if(preg_match('/\.'.$type.'$/i',$file['name']) && !preg_match('/\/(test|tests|src|node_modules|spec|docs|examples?|locales?|i18n)\//i',$file['name'])){
			$files[]=ltrim($file['name'],'/');
		}
	}
	$rank=function($file){
		$score=substr_count($file,'/');
		if(preg_match('/(umd|iife|browser|bundle|standalone|global)/i',$file)){$score-=4;}
		if(preg_match('/\.min\./i',$file)){$score-=2;}
		if(preg_match('/^dist\//i',$file)){$score-=2;}
		if(preg_match('/(esm|\bes\b|cjs|commonjs|module|node)/i',$file)){$score+=8;}
		return $score;
	};
	usort($files,function($a,$b) use ($rank){return array($rank($a),strlen($a),$a)<=>array($rank($b),strlen($b),$b);});
	return array_slice($files,0,300);
}
//---------- begin function extrasLookup
/**
* @describe finds the version and the file to use, downloads it and returns what the preview shows. When no file
*	works by itself it returns the files to choose from
* @param req array - $_REQUEST, or lookup from extrasSearch. lib_list=1 always returns the files to choose from
* @return array - values for the lookup view
* @usage $lookup=extrasLookup($_REQUEST);
*/
function extrasLookup($req){
	if(!strlen(trim((string)($req['lib_name'] ?? '')))){
		$req['lib_name']=extrasNameFor((string)($req['lib_package'] ?? ''),(string)($req['lib_url'] ?? ''));
	}
	$in=extrasInput($req);
	if(isset($in['error'])){return array('error'=>$in['error']);}
	$rtn=array('error'=>'','name'=>$in['name'],'type'=>$in['type'],'package'=>$in['package'],'url'=>$in['url'],'version'=>$in['version'],'files'=>'','sha256'=>'','choices'=>array(),'why'=>'','notes'=>array(),'checks'=>array());
	$tries=array($in['files']);
	$choices=array();
	if(strlen($in['url'])){
		$rtn['notes'][]="This link doesn't say which package it is, so WaSQL can't tell you about new versions or vulnerabilities.";
	}
	else{
		$known=extrasManifestFor($in['package'],$in['type'],$in['name']);
		if(!strlen($in['version'])){
			$answer=extrasApi(array('v'=>array(extrasNpmUrl($in['package'],'/resolved?specifier='.($known['track'] ?? 'latest')),null)));
			$in['version']=$rtn['version']=(string)($answer['v']['version'] ?? '');
			if(!strlen($in['version'])){return array('error'=>"Could not find a library called {$in['package']}.");}
		}
		$answer=extrasApi(array('e'=>array(extrasNpmUrl($in['package'],"@{$in['version']}/entrypoints"),null)));
		$entry=(array)($answer['e']['entrypoints'] ?? array());
		if(!count($in['files'])){
			$choices=extrasPackageFiles($in['package'],$in['version'],$in['type']);
			if(!count($choices)){return array('error'=>"{$in['package']} {$in['version']} has no {$in['type']} files, or that version does not exist.");}
			if(!empty($req['lib_list'])){
				$rtn['choices']=$choices;
				return $rtn;
			}
			//the files WaSQL knows, then the one the package names, then the likeliest others
			$tries=array();
			if(!empty($known['files'])){$tries[]=$known['files'];}
			if(!empty($entry[$in['type']]['file'])){$tries[]=array(ltrim($entry[$in['type']]['file'],'/'));}
			foreach(array_slice($choices,0,2) as $file){$tries[]=array($file);}
		}
		$other=$in['type']=='js'?'css':'js';
		if($other=='css' && !empty($entry['css']['file']) && !getDBCount(array('-table'=>'_extras','package'=>$in['package'],'etype'=>'css','active'=>1))){
			$rtn['notes'][]='It also has a stylesheet. After you save this, look it up on the CSS tab too.';
		}
	}
	$lib=array('error'=>'No file was found.');
	foreach($tries as $files){
		$in['files']=$files;
		$lib=extrasFetchLibrary($in);
		if(!isset($lib['error'])){break;}
	}
	if(isset($lib['error'])){
		if(!count($choices)){return array('error'=>$lib['error']);}
		$rtn['choices']=$choices;
		$rtn['why']=$lib['error'];
		return $rtn;
	}
	if(!strlen($in['url'])){
		$check=extrasCheck(array(array('package'=>$in['package'],'version'=>$in['version'],'type'=>$in['type'])));
		$rtn['checks']=extrasRows(array(array('name'=>$in['name'],'type'=>$in['type'],'package'=>$in['package'],'version'=>$in['version'],'latest'=>$check[0]['latest'],'vulns'=>$check[0]['vulns'],'error'=>$check[0]['error'],'checked'=>true)));
	}
	$rtn['files']=implode("\n",$in['files']);
	$rtn['sha256']=$lib['sha256'];
	$rtn['size']=round(strlen($lib['content'])/1024).' KB';
	$rtn['notes']=array_merge($rtn['notes'],$lib['notes']);
	return $rtn;
}
//---------- begin function extrasSave
/**
* @describe second step of registering: downloads the previewed library again and stores it
* @param req array - $_REQUEST
* @return string - error, blank when it worked
* @usage $error=extrasSave($_REQUEST);
*/
function extrasSave($req){
	$in=extrasInput($req);
	if(isset($in['error'])){return $in['error'];}
	if(!strlen($in['url']) && (!strlen($in['version']) || !count($in['files']))){return 'Choose a version and at least one file.';}
	$lib=extrasFetchLibrary($in);
	if(isset($lib['error'])){return $lib['error'];}
	if(!hash_equals($lib['sha256'],(string)($req['lib_sha256'] ?? ''))){return 'The file changed since the preview. Look it up again.';}
	return extrasStore($in,$lib);
}
//---------- begin function extrasStore
/**
* @describe stores a library, makes it the active one and keeps the version it replaces for rollback
* @param in array - name, type, package, version, files (array), url
* @param lib array - content and sha256
* @param check boolean - also look up new versions and vulnerabilities
* @return string - error, blank when it worked
* @usage $error=extrasStore($in,$lib);
*/
function extrasStore($in,$lib,$check=true){
	$id=addDBRecord(array(
		'-table'=>'_extras',
		'name'=>$in['name'],
		'etype'=>$in['type'],
		'package'=>$in['package'],
		'version'=>$in['version'],
		'files'=>implode("\n",$in['files']),
		'source_url'=>$in['url'],
		'content'=>$lib['content'],
		'content_size'=>strlen($lib['content']),
		'sha256'=>$lib['sha256'],
		'active'=>0
	));
	if(!isNum($id)){return 'The database could not store it: '.substr(strip_tags((string)$id),0,300);}
	$id=(int)$id;
	//a small max_allowed_packet or an old character set can change what was saved
	if(hash('sha256',wasqlGetExtraContent($id))!==$lib['sha256']){
		delDBRecord(array('-table'=>'_extras','-where'=>"_id={$id}"));
		return 'The database changed the file while saving it, so it was not used.';
	}
	$where=extrasWhere($in['name'],$in['type']);
	//keep only the version being replaced
	delDBRecord(array('-table'=>'_extras','-where'=>"{$where} and active=0 and _id != {$id}"));
	$ok=editDBRecord(array('-table'=>'_extras','-where'=>"{$where} and _id != {$id}",'active'=>0));
	$ok=editDBRecord(array('-table'=>'_extras','-where'=>"_id={$id}",'active'=>1));
	minifyCleanMin();
	if($check && strlen($in['package'])){
		$results=extrasCheck(array($id=>array('package'=>$in['package'],'version'=>$in['version'],'type'=>$in['type'])));
		extrasSaveCheck($id,$results[$id]);
	}
	return '';
}
//---------- begin function extrasWhere
/**
* @describe returns the where clause for every version of one library
* @param name string
* @param type string
* @return string
* @usage $where=extrasWhere('quill','js');
*/
function extrasWhere($name,$type){
	return "name='".databaseEscapeString($name)."' and etype='".($type=='css'?'css':'js')."'";
}
//---------- begin function extrasActiveRow
/**
* @describe returns the active _extras row with this id, without its content
* @param id integer
* @return array|null
* @usage $rec=extrasActiveRow(5);
*/
function extrasActiveRow($id){
	$rec=getDBRecord(array('-table'=>'_extras','_id'=>(int)$id,'active'=>1,'-fields'=>'_id,name,etype,package,version,files,latest_version','-nocache'=>1));
	return isset($rec['_id'])?$rec:null;
}
//---------- begin function extrasUpdate
/**
* @describe replaces a registered library with the newest version
* @param id integer - _id of the active row
* @return string - error, blank when it worked
* @usage $error=extrasUpdate(5);
*/
function extrasUpdate($id){
	$rec=extrasActiveRow($id);
	if($rec===null){return 'That library is no longer in the list.';}
	$check=extrasCheck(array(array('package'=>$rec['package'],'version'=>$rec['version'],'type'=>$rec['etype'])));
	$latest=$check[0]['latest'];
	if(!strlen($latest)){return $check[0]['error'];}
	if(!version_compare($latest,(string)$rec['version'],'>')){return 'It is already the newest version.';}
	//the newest version is not always the safest one
	$new=extrasCheck(array(array('package'=>$rec['package'],'version'=>$latest,'type'=>$rec['etype'])));
	if(count($new[0]['vulns']) && !strlen($check[0]['error']) && !count($check[0]['vulns'])){
		return "Not updated: version {$latest} has a known vulnerability and yours does not. To use it anyway, register it with that version number.";
	}
	$in=array('name'=>$rec['name'],'type'=>$rec['etype'],'package'=>$rec['package'],'version'=>$latest,'url'=>'','files'=>array_values(array_filter(preg_split('/[\r\n]+/',(string)$rec['files']))));
	$lib=count($in['files'])?extrasFetchLibrary($in):array('error'=>'The files to use are not known.');
	if(isset($lib['error'])){
		//new major versions often move their files
		$known=extrasManifestFor($rec['package'],$rec['etype'],$rec['name']);
		if(empty($known['files']) || $known['files']==$in['files']){return $lib['error'].' Register it again and choose the files.';}
		$in['files']=$known['files'];
		$lib=extrasFetchLibrary($in);
		if(isset($lib['error'])){return $lib['error'];}
	}
	return extrasStore($in,$lib);
}
//---------- begin function extrasInstall
/**
* @describe registers a newer version of a shipped css or js library on this site
* @param i integer - its place in extras.json
* @param version string - the version that was shown on the button
* @return string - error, blank when it worked
* @usage $error=extrasInstall(12,'5.16.0');
*/
function extrasInstall($i,$version){
	$lib=extrasManifest()[(int)$i] ?? null;
	if(!is_array($lib) || !in_array($lib['type'],array('js','css'),true) || !empty($lib['custom']) || !empty($lib['patched']) || empty($lib['version'])){return 'That library can not be updated here.';}
	if(getDBCount(array('-table'=>'_extras','name'=>$lib['name'],'etype'=>$lib['type'],'active'=>1))){return "{$lib['name']} is already registered on this site. Update it in the list above.";}
	$version=(string)$version;
	if(!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/',$version) || !version_compare($version,$lib['version'],'>')){return 'That version is not newer. Check again.';}
	$check=extrasCheck(array(
		array('package'=>$lib['package'],'version'=>$lib['version'],'type'=>$lib['type']),
		array('package'=>$lib['package'],'version'=>$version,'type'=>$lib['type'])
	));
	if(strlen($check[1]['error'])){return "Not updated: {$check[1]['error']}. Try again later.";}
	$patched=$lib['patched'] ?? array();
	$holes=array_filter($check[0]['vulns'],function($vuln) use ($patched){return !in_array($vuln['id'],$patched);});
	if(count($check[1]['vulns'])>count($holes)){return "Not updated: version {$version} has more known vulnerabilities than the shipped one.";}
	$found=extrasLookup(array('lib_name'=>$lib['name'],'lib_type'=>$lib['type'],'lib_package'=>$lib['package'],'lib_version'=>$version));
	if(strlen($found['error'])){return $found['error'];}
	if(count($found['choices'])){return "WaSQL could not tell which file of {$lib['package']} {$version} to use. Add it with Register a library and choose the file.";}
	return extrasSave(array(
		'lib_name'=>$found['name'],
		'lib_type'=>$found['type'],
		'lib_package'=>$found['package'],
		'lib_version'=>$found['version'],
		'lib_files'=>$found['files'],
		'lib_sha256'=>$found['sha256']
	));
}
//---------- begin function extrasRollback
/**
* @describe goes back to the version a library had before
* @param id integer - _id of the active row
* @return string - error, blank when it worked
* @usage $error=extrasRollback(5);
*/
function extrasRollback($id){
	$rec=extrasActiveRow($id);
	if($rec===null){return 'That library is no longer in the list.';}
	$old=getDBRecord(array('-table'=>'_extras','name'=>$rec['name'],'etype'=>$rec['etype'],'active'=>0,'-fields'=>'_id','-order'=>'_id desc','-nocache'=>1));
	if(!isset($old['_id'])){return 'There is no older version to go back to.';}
	$ok=editDBRecord(array('-table'=>'_extras','-where'=>"_id={$rec['_id']}",'active'=>0));
	$ok=editDBRecord(array('-table'=>'_extras','-where'=>"_id={$old['_id']}",'active'=>1));
	minifyCleanMin();
	return '';
}
//---------- begin function extrasRemove
/**
* @describe removes a registered library, with the version kept for rollback
* @param id integer - _id of the active row
* @return string - error, blank when it worked
* @usage $error=extrasRemove(5);
*/
function extrasRemove($id){
	$rec=extrasActiveRow($id);
	if($rec===null){return 'That library is no longer in the list.';}
	$ok=delDBRecord(array('-table'=>'_extras','-where'=>extrasWhere($rec['name'],$rec['etype'])));
	minifyCleanMin();
	return $ok===true?'':'It could not be removed.';
}
//---------- begin function extrasRetiring
/**
* @describe returns the shipped css and js files that are being removed from WaSQL and are still on this server
* @param min array - js and css => true when the site uses minified files
* @return array - each has name, type, package, version and path
* @usage $libs=extrasRetiring(array('js'=>true,'css'=>false));
*/
function extrasRetiring($min){
	$libs=array();
	foreach(extrasManifest() as $lib){
		if(($lib['action'] ?? '')!='retire'){continue;}
		$names=array($lib['name']);
		//loadExtrasCss('bootstrap') uses a different copy than minifyCssFile('bootstrap')
		if($lib['name']=='bootstrap' && $lib['type']=='css'){$names[]='bootstrap/css/bootstrap';}
		foreach($names as $name){
			$path=extrasShippedPath($name,$lib['type']);
			if(!strlen($path)){continue;}
			$small=preg_replace('/\.'.$lib['type'].'$/',".min.{$lib['type']}",$path);
			if($min[$lib['type']] && is_file($small)){$path=$small;}
			$libs[]=array('name'=>$name,'type'=>$lib['type'],'package'=>$lib['package'] ?? '','version'=>$lib['version'] ?? '','path'=>$path);
		}
	}
	return $libs;
}
//---------- begin function extrasAdopt
/**
* @describe copies the shipped libraries that are being removed from WaSQL into this site's _extras table, when
*	the site's pages or templates use them. Prints what it does. Used by wasql_extras.php
* @param apply boolean - false only shows what would be copied
* @return integer - 0 when all is well, 1 when something needs attention
* @usage $code=extrasAdopt(true);
*/
function extrasAdopt($apply=false){
	global $CONFIG;
	if(!isDBTable('_pages')){
		echo "  no _pages table, or no connection to the database\n";
		return 1;
	}
	$libs=extrasRetiring(array('js'=>!empty($CONFIG['minify_js']),'css'=>!empty($CONFIG['minify_css'])));
	if(!count($libs)){
		echo "  the files to copy are not on this server any more\n";
		return 1;
	}
	$names=array();
	foreach($libs as $lib){$names[preg_replace('/\/.*$/','',$lib['name'])]=array();}
	$links=array();
	foreach(array('_pages','_templates') as $table){
		$info=getDBFieldInfo($table);
		$fields=array_values(array_intersect(array('body','functions','controller','js','css'),array_keys((array)$info)));
		$recs=getDBRecords(array('-table'=>$table,'-fields'=>'_id,name,'.implode(',',$fields),'-nocache'=>1));
		if(!is_array($recs)){
			if(getDBCount(array('-table'=>$table))==0){continue;}
			echo "  could not read {$table}\n";
			return 1;
		}
		foreach($recs as $rec){
			foreach($fields as $field){
				$code=(string)$rec[$field];
				$where="{$table} {$rec['name']} ({$field})";
				preg_match_all('/\/wfiles\/(js|css)\/extras\/([a-z0-9_\-]+)[a-z0-9_\-\.\/]*/i',$code,$found,PREG_SET_ORDER);
				foreach($found as $link){
					if(isset($names[strtolower($link[2])])){$links["{$where}: {$link[0]}"]=1;}
				}
				//any quoted mention counts, since the name can be in a variable. An extra copy does no harm
				if(!preg_match('/loadExtras(Js|Css)?\s*\(|minify(Js|Css)File\s*\(|loadJsFile\s*\(/i',$code)){continue;}
				foreach(array_keys($names) as $name){
					if(preg_match('/["\'](?:[^"\'\r\n]*,)?\s*'.preg_quote($name,'/').'(?:\/css\/bootstrap)?\s*(?:,[^"\'\r\n]*)?["\']/i',$code)){$names[$name][$where]=1;}
				}
			}
		}
	}
	//minifyJsFile('bootstrap') adds jquery1 by itself
	if(count($names['bootstrap'] ?? array())){$names['jquery1']=($names['jquery1'] ?? array())+array('needed by bootstrap'=>1);}
	$have=array();
	if(isDBTable('_extras')){
		$recs=getDBRecords(array('-table'=>'_extras','active'=>1,'-fields'=>'_id,name,etype','-nocache'=>1));
		foreach((array)$recs as $rec){
			if(isset($rec['_id'])){$have["{$rec['etype']}:{$rec['name']}"]=1;}
		}
	}
	elseif($apply && createWasqlTable('_extras')!=1){
		echo "  could not create the _extras table\n";
		return 1;
	}
	$code=0;
	$count=0;
	foreach($libs as $lib){
		$used=$names[preg_replace('/\/.*$/','',$lib['name'])];
		if(!count($used)){continue;}
		$count++;
		$label="{$lib['name']} ({$lib['type']}) {$lib['version']}";
		if(isset($have["{$lib['type']}:{$lib['name']}"])){
			echo "  has it   {$label}\n";
			continue;
		}
		if(!$apply){
			echo "  would copy {$label}, used by ".implode(', ',array_slice(array_keys($used),0,3)).(count($used)>3?' and '.(count($used)-3).' more':'')."\n";
			continue;
		}
		$content=(string)file_get_contents($lib['path']);
		$error=extrasStore(
			array('name'=>$lib['name'],'type'=>$lib['type'],'package'=>$lib['package'],'version'=>$lib['version'],'files'=>array(),'url'=>''),
			array('content'=>$content,'sha256'=>hash('sha256',$content)),
			false
		);
		if(strlen($error)){$code=1;}
		echo strlen($error)?"  FAILED   {$label}: {$error}\n":"  copied   {$label}\n";
	}
	if(!$count){echo "  uses none of them\n";}
	foreach(array_keys($links) as $link){
		$code=1;
		echo "  EDIT BY HAND, links to the file: {$link}\n";
	}
	return $code;
}
//---------- begin function extrasPanels
/**
* @describe splits the library lists into one panel for each tab
* @param registered array - from extrasRegistered
* @param shipped array - from extrasShipped
* @param unpinned array - from extrasUnpinnedUrls
* @return array - js, css and php, each with kind, registered, shipped, unpinned, vulnerable (how many)
*	and retire_commands (what to run on the server, when some shipped libraries are being removed)
* @usage $panels=extrasPanels(extrasRegistered(),extrasShipped(),extrasUnpinnedUrls());
*/
function extrasPanels($registered,$shipped,$unpinned){
	$panels=array();
	foreach(array('js','css','php') as $kind){
		$ofKind=function($row) use ($kind){return $row['type']==$kind;};
		$panel=array(
			'kind'=>$kind,
			'registered'=>array_values(array_filter($registered,$ofKind)),
			'shipped'=>array_values(array_filter($shipped,$ofKind)),
			'unpinned'=>array_values(array_filter($unpinned,$ofKind))
		);
		//a shipped copy that this site replaced is not in use here
		$names=array_column($panel['registered'],'name');
		foreach($panel['shipped'] as $i=>$row){
			if(!in_array($row['name'],$names)){continue;}
			$panel['shipped'][$i]['can_install']=0;
			$panel['shipped'][$i]['action_note']='Replaced on this site';
		}
		$panel['vulnerable']=count(array_filter(array_merge($panel['registered'],$panel['shipped']),function($row) use ($names){
			return $row['status']=='vulnerable' && (isset($row['id']) || !in_array($row['name'],$names));
		}));
		$panel['retire_commands']=array();
		if(count(array_filter(array_column($panel['shipped'],'retire'),'strlen'))){
			$panel['retire_commands']=array(
				(isWindows()?'cd /d ':'cd ').escapeshellarg(dirname(dirname(__DIR__))),
				'php wasql_extras.php',
				'php wasql_extras.php --apply'
			);
		}
		$panels[]=$panel;
	}
	return $panels;
}
//---------- begin function extrasUnpinnedUrls
/**
* @describe returns the addresses this site's code loads into its bundles straight from the web
* @return array - each has type, url and used (page and template names)
* @usage $rows=extrasUnpinnedUrls();
*/
function extrasUnpinnedUrls(){
	$found=array();
	foreach(array('_pages'=>'page','_templates'=>'template') as $table=>$label){
		$where=array();
		$fields=array('functions','body');
		if($table=='_pages'){$fields[]='controller';}
		foreach($fields as $field){
			$where[]="({$field} like '%http%' and ({$field} like '%loadExtrasJs%' or {$field} like '%loadExtrasCss%' or {$field} like '%minifyJsFile%' or {$field} like '%minifyCssFile%'))";
		}
		$recs=getDBRecords(array('-table'=>$table,'-fields'=>'_id,name,'.implode(',',$fields),'-where'=>implode(' or ',$where)));
		foreach((array)$recs as $rec){
			if(!isset($rec['_id'])){continue;}
			foreach($fields as $field){
				if(!preg_match_all('/(loadExtras|minify)(Js|Css)(File)?\s*\(([^;]*)/i',(string)$rec[$field],$calls,PREG_SET_ORDER)){continue;}
				foreach($calls as $call){
					preg_match_all('/https?:\/\/[^\s"\',\)]+/i',$call[4],$urls);
					foreach($urls[0] as $url){
						if(extrasHasUrl($url,strtolower($call[2]))){continue;}
						$found[strtolower($call[2])][$url]["{$label} {$rec['name']}"]=1;
					}
				}
			}
		}
	}
	$rows=array();
	foreach($found as $type=>$urls){
		foreach($urls as $url=>$used){$rows[]=array('type'=>$type,'url'=>encodeHtml(preg_replace('/([\?&](key|token|apikey)=)[^&]+/i','$1...',$url)),'used'=>encodeHtml(implode(', ',array_keys($used))));}
	}
	return $rows;
}
//---------- begin function extrasHasUrl
/**
* @describe returns true if an address is stored in _extras. wasqlGetExtra can't tell here: it is off in the backend
* @param url string
* @param type string - js or css
* @return boolean
* @usage if(extrasHasUrl($url,'js')){continue;}
*/
function extrasHasUrl($url,$type){
	return getDBCount(array('-table'=>'_extras','source_url'=>$url,'etype'=>$type,'active'=>1))>0;
}
?>
