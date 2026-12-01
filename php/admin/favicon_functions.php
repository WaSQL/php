<?php
/*
	Favicon Generator (admin menu: _menu=favicon)
	  The browser renders every PNG size from the uploaded master image (PNG/JPG/WebP/SVG) on a
	  <canvas> - that is what lets SVG masters work without Imagick on the server, and makes the
	  live previews free. PHP then validates those PNGs, builds favicon.ico (PNG-embedded ICO
	  entries), sanitizes/augments favicon.svg, writes site.webmanifest + the HTML snippet, and
	  offers: zip download, "Install to this site" (writes into the web root, backing up whatever
	  it replaces), and a live-URL favicon checker.
	Generated sets live in php/temp/favicon_{host}_{token}/ and are cleaned up after a day.
*/

//---------- begin function faviconSizes ----
/**
 * @describe the PNG outputs the browser must post, keyed by request field, with the file each
 *   becomes (null = used only inside favicon.ico) and its pixel size.
 * @return array field => [file, size]
 * @usage foreach(faviconSizes() as $field=>$info){...}
 */
function faviconSizes(){
	return array(
		'png16'=>array('file'=>null,'size'=>16),
		'png32'=>array('file'=>null,'size'=>32),
		'png48'=>array('file'=>null,'size'=>48),
		'png96'=>array('file'=>'favicon-96x96.png','size'=>96),
		'png180'=>array('file'=>'apple-touch-icon.png','size'=>180),
		'png192'=>array('file'=>'web-app-manifest-192x192.png','size'=>192),
		'png512'=>array('file'=>'web-app-manifest-512x512.png','size'=>512)
	);
}

//---------- begin function faviconFileNames ----
/**
 * @describe every file name a generated set can contain (used for install/backup/listing).
 * @return array of file names
 * @usage $names=faviconFileNames();
 */
function faviconFileNames(){
	return array('favicon.ico','favicon.svg','favicon-96x96.png','apple-touch-icon.png','web-app-manifest-192x192.png','web-app-manifest-512x512.png','site.webmanifest','favicon-snippet.html');
}

//---------- begin function faviconHost ----
/**
 * @describe the current host name, made safe for use in a directory/file name.
 * @return string
 * @usage $host=faviconHost();
 */
function faviconHost(){
	$host=isset($_SERVER['HTTP_HOST'])?strtolower($_SERVER['HTTP_HOST']):'localhost';
	$host=preg_replace('/[^a-z0-9\.\-]+/','-',$host);
	$host=trim($host,'-');
	return strlen($host)?$host:'localhost';
}

//---------- begin function faviconWorkDir ----
/**
 * @describe the temp directory holding one generated set. Returns '' for a malformed token.
 * @param token string - hex token issued by faviconGenerate
 * @return string absolute path (not guaranteed to exist)
 * @usage $dir=faviconWorkDir($_REQUEST['token']);
 */
function faviconWorkDir($token){
	if(!preg_match('/^[a-f0-9]{24}$/',(string)$token)){return '';}
	return rtrim(getWasqlTempPath(),'/\\').DIRECTORY_SEPARATOR.'favicon_'.faviconHost().'_'.$token;
}

//---------- begin function faviconCleanup ----
/**
 * @describe delete generated sets older than a day so php/temp does not fill up.
 * @return void
 * @usage faviconCleanup();
 */
function faviconCleanup(){
	$dirs=glob(rtrim(getWasqlTempPath(),'/\\').DIRECTORY_SEPARATOR.'favicon_*',GLOB_ONLYDIR);
	if(!is_array($dirs)){return;}
	foreach($dirs as $dir){
		if(filemtime($dir) > time()-86400){continue;}
		foreach(glob($dir.DIRECTORY_SEPARATOR.'*') as $file){
			if(is_file($file)){@unlink($file);}
		}
		@rmdir($dir);
	}
}

//---------- begin function faviconNormalizePath ----
/**
 * @describe normalize the URL path the icons are served from: always starts and ends with "/",
 *   only safe path characters, never "..". Returns '' when the value is unusable.
 * @param path string - e.g. "/", "/icons", "icons/"
 * @return string e.g. "/" or "/icons/"
 * @usage $path=faviconNormalizePath($_REQUEST['path']);
 */
function faviconNormalizePath($path){
	$path=trim(str_replace('\\','/',(string)$path));
	if(!strlen($path)){return '/';}
	if(!preg_match('#^[a-zA-Z0-9_\-/\.]+$#',$path)){return '';}
	if(preg_match('#(^|/)\.\.?(/|$)#',$path)){return '';}
	$path='/'.trim($path,'/').'/';
	$path=preg_replace('#/+#','/',$path);
	return $path;
}

//---------- begin function faviconColor ----
/**
 * @describe validate a #rrggbb color, falling back to a default.
 * @param color string
 * @param default string
 * @return string
 * @usage $c=faviconColor($_REQUEST['theme_color'],'#ffffff');
 */
function faviconColor($color,$default='#ffffff'){
	$color=trim((string)$color);
	return preg_match('/^#[0-9a-fA-F]{6}$/',$color)?strtolower($color):$default;
}

//---------- begin function faviconDecodePng ----
/**
 * @describe decode a posted "data:image/png;base64,..." URL and confirm it is a real PNG of the
 *   expected square size.
 * @param dataurl string
 * @param size int - expected width and height
 * @return array ['bytes'=>raw png] or ['error'=>message]
 * @usage $png=faviconDecodePng($_REQUEST['png32'],32);
 */
function faviconDecodePng($dataurl,$size){
	if(!preg_match('/^data:image\/png;base64,([A-Za-z0-9\+\/=]+)$/',trim((string)$dataurl),$m)){
		return array('error'=>"{$size}x{$size} image is missing or not a PNG data URL");
	}
	$bytes=base64_decode($m[1],true);
	if($bytes===false || substr($bytes,0,8)!=="\x89PNG\r\n\x1a\n"){
		return array('error'=>"{$size}x{$size} image is not a valid PNG");
	}
	$info=@getimagesizefromstring($bytes);
	if(!is_array($info) || $info[0]!=$size || $info[1]!=$size){
		return array('error'=>"{$size}x{$size} image has the wrong dimensions");
	}
	return array('bytes'=>$bytes);
}

//---------- begin function faviconBuildIco ----
/**
 * @describe build a .ico file whose entries are PNG images (supported by every browser since
 *   IE/Vista). GD cannot write ICO, but the container is just a header + directory + payloads.
 * @param pngs array size => raw png bytes (sizes up to 256)
 * @return string raw .ico bytes
 * @usage $ico=faviconBuildIco(array(16=>$p16,32=>$p32,48=>$p48));
 */
function faviconBuildIco($pngs){
	ksort($pngs);
	$count=count($pngs);
	$header=pack('vvv',0,1,$count);
	$dir='';
	$data='';
	$offset=6+16*$count;
	foreach($pngs as $size=>$bytes){
		$dim=$size>=256?0:$size;
		$dir.=pack('CCCCvvVV',$dim,$dim,0,0,1,32,strlen($bytes),$offset);
		$data.=$bytes;
		$offset+=strlen($bytes);
	}
	return $header.$dir.$data;
}

//---------- begin function faviconIcoSizes ----
/**
 * @describe read the image sizes listed in a .ico file's directory.
 * @param bytes string raw .ico
 * @return array of ints (empty if not an ICO)
 * @usage $sizes=faviconIcoSizes($body);
 */
function faviconIcoSizes($bytes){
	if(strlen($bytes) < 6){return array();}
	$h=unpack('vreserved/vtype/vcount',substr($bytes,0,6));
	if($h['reserved']!=0 || $h['type']!=1 || $h['count']<1 || strlen($bytes) < 6+16*$h['count']){return array();}
	$sizes=array();
	for($i=0;$i<$h['count'];$i++){
		$e=unpack('Cw/Ch',substr($bytes,6+16*$i,2));
		$sizes[]=$e['w']==0?256:$e['w'];
	}
	sort($sizes);
	return array_values(array_unique($sizes));
}

//---------- begin function faviconSanitizeSvg ----
/**
 * @describe make an uploaded SVG safe to publish as favicon.svg: drop scripts, event handlers,
 *   foreignObject and javascript: links. Optionally add a dark-mode rule that inverts the art
 *   when the browser UI is dark (the reason favicon.svg exists at all).
 * @param svg string - raw SVG markup
 * @param darkmode string - 'none' or 'invert'
 * @return array ['svg'=>markup] or ['error'=>message]
 * @usage $res=faviconSanitizeSvg($_REQUEST['svg_source'],'invert');
 */
function faviconSanitizeSvg($svg,$darkmode='none'){
	$svg=trim((string)$svg);
	if(!strlen($svg)){return array('error'=>'empty SVG');}
	if(strlen($svg) > 2*1024*1024){return array('error'=>'SVG is larger than 2MB');}
	if(stripos($svg,'<!ENTITY')!==false){return array('error'=>'SVG contains entity declarations, which are not allowed');}
	$dom=new DOMDocument();
	$prev=libxml_use_internal_errors(true);
	$ok=$dom->loadXML($svg,LIBXML_NONET);
	libxml_clear_errors();
	libxml_use_internal_errors($prev);
	if(!$ok || !$dom->documentElement || strtolower($dom->documentElement->localName)!='svg'){
		return array('error'=>'not a valid SVG document');
	}
	$root=$dom->documentElement;
	//remove dangerous elements
	$xpath=new DOMXPath($dom);
	$remove=array();
	foreach($xpath->query('//*') as $el){
		$name=strtolower($el->localName);
		if(in_array($name,array('script','foreignobject','iframe','embed','object'))){$remove[]=$el;continue;}
		$drop=array();
		foreach($el->attributes as $att){
			$aname=strtolower($att->name);
			$aval=strtolower(preg_replace('/\s+/','',$att->value));
			if(strpos($aname,'on')===0){$drop[]=$att->name;continue;}
			if(($aname=='href' || $aname=='xlink:href') && (strpos($aval,'javascript:')===0 || strpos($aval,'data:text')===0)){$drop[]=$att->name;}
		}
		foreach($drop as $aname){$el->removeAttribute($aname);}
	}
	foreach($remove as $el){
		if($el->parentNode){$el->parentNode->removeChild($el);}
	}
	if($darkmode=='invert'){
		$ns='http://www.w3.org/2000/svg';
		$g=$dom->createElementNS($ns,'g');
		$g->setAttribute('class','wasql-fav-art');
		$keep=array();
		while($root->firstChild){
			$child=$root->firstChild;
			//keep defs/style/title at the top level
			if($child->nodeType==XML_ELEMENT_NODE && in_array(strtolower($child->localName),array('defs','style','title','desc','metadata'))){
				$root->removeChild($child);
				$keep[]=$child;
				continue;
			}
			$root->removeChild($child);
			$g->appendChild($child);
		}
		$style=$dom->createElementNS($ns,'style');
		$style->appendChild($dom->createTextNode('@media (prefers-color-scheme: dark){.wasql-fav-art{filter:invert(1) hue-rotate(180deg);}}'));
		$root->appendChild($style);
		foreach($keep as $child){$root->appendChild($child);}
		$root->appendChild($g);
	}
	$out=$dom->saveXML($root);
	return array('svg'=>'<?xml version="1.0" encoding="UTF-8"?>'."\n".$out."\n");
}

//---------- begin function faviconSettingsFromRequest ----
/**
 * @describe collect and validate the generator settings from the request.
 * @return array settings
 * @usage $s=faviconSettingsFromRequest();
 */
function faviconSettingsFromRequest(){
	$name=trim((string)(isset($_REQUEST['app_name'])?$_REQUEST['app_name']:''));
	$short=trim((string)(isset($_REQUEST['short_name'])?$_REQUEST['short_name']:''));
	if(!strlen($name)){$name=faviconHost();}
	if(!strlen($short)){$short=$name;}
	$display=isset($_REQUEST['display'])?strtolower($_REQUEST['display']):'standalone';
	if(!in_array($display,array('standalone','minimal-ui','fullscreen','browser'))){$display='standalone';}
	$darkmode=isset($_REQUEST['svg_darkmode']) && $_REQUEST['svg_darkmode']=='invert'?'invert':'none';
	return array(
		'app_name'=>commonStrlen($name)>100?mb_substr($name,0,100):$name,
		'short_name'=>commonStrlen($short)>30?mb_substr($short,0,30):$short,
		'theme_color'=>faviconColor(isset($_REQUEST['theme_color'])?$_REQUEST['theme_color']:'','#ffffff'),
		'manifest_bg'=>faviconColor(isset($_REQUEST['manifest_bg'])?$_REQUEST['manifest_bg']:'','#ffffff'),
		'display'=>$display,
		'maskable'=>!empty($_REQUEST['maskable'])?1:0,
		'path'=>faviconNormalizePath(isset($_REQUEST['path'])?$_REQUEST['path']:'/'),
		'version'=>preg_replace('/[^a-zA-Z0-9\.\-_]+/','',(string)(isset($_REQUEST['version'])?$_REQUEST['version']:'')),
		'svg_darkmode'=>$darkmode
	);
}

//---------- begin function faviconManifest ----
/**
 * @describe build site.webmanifest JSON.
 * @param s array settings
 * @return string JSON
 * @usage $json=faviconManifest($settings);
 */
function faviconManifest($s){
	$purpose=$s['maskable']?'maskable':'any';
	$manifest=array(
		'name'=>$s['app_name'],
		'short_name'=>$s['short_name'],
		'icons'=>array(
			array('src'=>$s['path'].'web-app-manifest-192x192.png','sizes'=>'192x192','type'=>'image/png','purpose'=>$purpose),
			array('src'=>$s['path'].'web-app-manifest-512x512.png','sizes'=>'512x512','type'=>'image/png','purpose'=>$purpose)
		),
		'theme_color'=>$s['theme_color'],
		'background_color'=>$s['manifest_bg'],
		'display'=>$s['display']
	);
	return json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
}

//---------- begin function faviconSnippet ----
/**
 * @describe build the HTML to paste into a template's <head>.
 * @param s array settings
 * @param hassvg boolean - whether favicon.svg is part of the set
 * @return string HTML
 * @usage $html=faviconSnippet($settings,true);
 */
function faviconSnippet($s,$hassvg){
	$p=$s['path'];
	$v=strlen($s['version'])?'?v='.$s['version']:'';
	$lines=array();
	$lines[]='<link rel="icon" type="image/png" href="'.$p.'favicon-96x96.png'.$v.'" sizes="96x96" />';
	if($hassvg){
		$lines[]='<link rel="icon" type="image/svg+xml" href="'.$p.'favicon.svg'.$v.'" />';
	}
	$lines[]='<link rel="shortcut icon" href="'.$p.'favicon.ico'.$v.'" />';
	$lines[]='<link rel="apple-touch-icon" sizes="180x180" href="'.$p.'apple-touch-icon.png'.$v.'" />';
	$lines[]='<meta name="apple-mobile-web-app-title" content="'.encodeHtml($s['short_name']).'" />';
	$lines[]='<link rel="manifest" href="'.$p.'site.webmanifest'.$v.'" />';
	$lines[]='<meta name="theme-color" content="'.$s['theme_color'].'" />';
	return implode("\n",$lines)."\n";
}

//---------- begin function faviconGenerate ----
/**
 * @describe validate the posted PNGs/SVG, write the whole favicon set into a new temp work dir,
 *   and return what the result view needs.
 * @return array ['error'=>message] or ['token','settings','files','snippet','hassvg']
 * @usage $res=faviconGenerate();
 */
function faviconGenerate(){
	faviconCleanup();
	$s=faviconSettingsFromRequest();
	if(!strlen($s['path'])){
		return array('error'=>'The icon path may only contain letters, numbers, "-", "_", "." and "/".');
	}
	$pngs=array();
	foreach(faviconSizes() as $field=>$info){
		$res=faviconDecodePng(isset($_REQUEST[$field])?$_REQUEST[$field]:'',$info['size']);
		if(isset($res['error'])){
			return array('error'=>$res['error'].' - select a master image and try again.');
		}
		$pngs[$field]=$res['bytes'];
	}
	$svg='';
	if(isset($_REQUEST['svg_source']) && strlen(trim($_REQUEST['svg_source']))){
		$res=faviconSanitizeSvg($_REQUEST['svg_source'],$s['svg_darkmode']);
		if(isset($res['error'])){
			return array('error'=>'favicon.svg: '.$res['error']);
		}
		$svg=$res['svg'];
	}
	$token=bin2hex(random_bytes(12));
	$dir=faviconWorkDir($token);
	if(!is_dir($dir) && !@mkdir($dir,0755,true)){
		return array('error'=>"Could not create the work directory {$dir}");
	}
	$files=array();
	$files['favicon.ico']=faviconBuildIco(array(16=>$pngs['png16'],32=>$pngs['png32'],48=>$pngs['png48']));
	if(strlen($svg)){$files['favicon.svg']=$svg;}
	foreach(faviconSizes() as $field=>$info){
		if(strlen($info['file'])){$files[$info['file']]=$pngs[$field];}
	}
	$files['site.webmanifest']=faviconManifest($s);
	$snippet=faviconSnippet($s,strlen($svg)>0);
	$files['favicon-snippet.html']=$snippet;
	$list=array();
	foreach($files as $name=>$bytes){
		if(file_put_contents($dir.DIRECTORY_SEPARATOR.$name,$bytes)===false){
			return array('error'=>"Could not write {$name}");
		}
		$list[]=array('name'=>$name,'size'=>verboseSize(strlen($bytes)),'url'=>'/php/admin.php?_menu=favicon&func=file&token='.$token.'&name='.rawurlencode($name));
	}
	file_put_contents($dir.DIRECTORY_SEPARATOR.'settings.json',json_encode($s));
	return array(
		'token'=>$token,
		'settings'=>$s,
		'files'=>$list,
		'snippet'=>$snippet,
		'hassvg'=>strlen($svg)>0
	);
}

//---------- begin function faviconLoadSet ----
/**
 * @describe load a generated set (settings + file list) by token.
 * @param token string
 * @return array ['dir','settings','files'=>[name=>path]] or ['error'=>message]
 * @usage $set=faviconLoadSet($_REQUEST['token']);
 */
function faviconLoadSet($token){
	$dir=faviconWorkDir($token);
	if(!strlen($dir) || !is_dir($dir) || !is_file($dir.DIRECTORY_SEPARATOR.'settings.json')){
		return array('error'=>'That favicon set has expired. Generate it again.');
	}
	$files=array();
	foreach(faviconFileNames() as $name){
		$path=$dir.DIRECTORY_SEPARATOR.$name;
		if(is_file($path)){$files[$name]=$path;}
	}
	$settings=json_decode(getFileContents($dir.DIRECTORY_SEPARATOR.'settings.json'),true);
	return array('dir'=>$dir,'settings'=>is_array($settings)?$settings:array(),'files'=>$files);
}

//---------- begin function faviconPushOne ----
/**
 * @describe stream one file of a generated set (for previewing/opening in a new tab). Exits.
 * @param token string
 * @param name string - one of faviconFileNames()
 * @return void (exits)
 * @usage faviconPushOne($_REQUEST['token'],$_REQUEST['name']);
 */
function faviconPushOne($token,$name){
	$set=faviconLoadSet($token);
	if(isset($set['error']) || !isset($set['files'][$name])){
		header('Content-type: text/plain');
		echo isset($set['error'])?$set['error']:'No such file in this set.';
		exit;
	}
	$types=array('ico'=>'image/x-icon','svg'=>'image/svg+xml','png'=>'image/png','webmanifest'=>'application/manifest+json','html'=>'text/plain');
	$ext=strtolower(getFileExtension($name));
	while(ob_get_level()){ob_end_clean();}
	header('Content-type: '.(isset($types[$ext])?$types[$ext]:'application/octet-stream'));
	header('X-Content-Type-Options: nosniff');
	header('Content-Length: '.filesize($set['files'][$name]));
	readfile($set['files'][$name]);
	exit;
}

//---------- begin function faviconDownloadZip ----
/**
 * @describe zip a generated set and push it to the browser as a download. Exits.
 * @param token string
 * @return void (exits)
 * @usage faviconDownloadZip($_REQUEST['token']);
 */
function faviconDownloadZip($token){
	$set=faviconLoadSet($token);
	if(isset($set['error'])){
		header('Content-type: text/plain');
		echo $set['error'];
		exit;
	}
	$zippath=rtrim(sys_get_temp_dir(),'/\\').DIRECTORY_SEPARATOR.'favicon-'.$token.'-'.mt_rand(1000,9999).'.zip';
	$zip=new ZipArchive();
	if($zip->open($zippath,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true){
		header('Content-type: text/plain');
		echo 'Could not build the favicon zip.';
		exit;
	}
	foreach($set['files'] as $name=>$path){
		$zip->addFile($path,$name);
	}
	$zip->close();
	pushFile($zippath,array('-filename'=>faviconHost().'-favicons-'.date('Y-m-d').'.zip','-ctype'=>'application/zip','-destroy'=>1));
	exit;
}

//---------- begin function faviconInstallDir ----
/**
 * @describe the absolute directory "Install to this site" writes to: this host's document root
 *   plus the icon path.
 * @param path string - normalized icon path ("/" or "/icons/")
 * @return string absolute path, or '' if there is no usable document root
 * @usage $dir=faviconInstallDir('/');
 */
function faviconInstallDir($path='/'){
	$root=isset($_SERVER['DOCUMENT_ROOT'])?rtrim(str_replace('\\','/',$_SERVER['DOCUMENT_ROOT']),'/'):'';
	if(!strlen($root) || !is_dir($root)){return '';}
	$path=faviconNormalizePath($path);
	if(!strlen($path)){return '';}
	return $root.rtrim($path,'/');
}

//---------- begin function faviconExistingFiles ----
/**
 * @describe list the favicon files already present in an install directory.
 * @param dir string - absolute directory
 * @return array of [name, size, modified]
 * @usage $rows=faviconExistingFiles(faviconInstallDir('/'));
 */
function faviconExistingFiles($dir){
	$rows=array();
	if(!strlen($dir) || !is_dir($dir)){return $rows;}
	foreach(faviconFileNames() as $name){
		if($name=='favicon-snippet.html'){continue;}
		$path=$dir.'/'.$name;
		if(!is_file($path)){continue;}
		$rows[]=array('name'=>$name,'size'=>verboseSize(filesize($path)),'modified'=>date('Y-m-d H:i',filemtime($path)));
	}
	return $rows;
}

//---------- begin function faviconInstall ----
/**
 * @describe copy a generated set into this site's web root (document root + icon path). Any
 *   file it would overwrite is first copied to php/temp/favicon_backups/{host}_{timestamp}/.
 *   The snippet is NOT installed - it goes into a template by hand.
 * @param token string
 * @return array ['dir','backup','installed'=>[names],'errors'=>[messages]] or ['error'=>message]
 * @usage $res=faviconInstall($_REQUEST['token']);
 */
function faviconInstall($token){
	$set=faviconLoadSet($token);
	if(isset($set['error'])){return $set;}
	$path=isset($set['settings']['path'])?$set['settings']['path']:'/';
	$dir=faviconInstallDir($path);
	if(!strlen($dir)){
		return array('error'=>'Could not determine this site\'s document root.');
	}
	if(!is_dir($dir) && !@mkdir($dir,0755,true)){
		return array('error'=>"Could not create {$dir}");
	}
	if(!is_writable($dir)){
		return array('error'=>"{$dir} is not writable by the web server.");
	}
	$backup='';
	$installed=array();
	$errors=array();
	foreach($set['files'] as $name=>$src){
		if($name=='favicon-snippet.html'){continue;}
		$dest=$dir.'/'.$name;
		if(is_file($dest)){
			if(!strlen($backup)){
				$backup=rtrim(getWasqlTempPath(),'/\\').DIRECTORY_SEPARATOR.'favicon_backups'.DIRECTORY_SEPARATOR.faviconHost().'_'.date('Ymd_His');
				if(!is_dir($backup)){@mkdir($backup,0755,true);}
			}
			if(!@copy($dest,$backup.DIRECTORY_SEPARATOR.$name)){
				$errors[]="Could not back up {$name} - left it untouched.";
				continue;
			}
		}
		if(@copy($src,$dest)){$installed[]=$name;}
		else{$errors[]="Could not write {$dest}";}
	}
	return array('dir'=>$dir,'backup'=>$backup,'installed'=>$installed,'errors'=>$errors,'snippet'=>faviconSnippet($set['settings'],isset($set['files']['favicon.svg'])));
}

//---------- begin function faviconFetch ----
/**
 * @describe GET a URL for the checker.
 * @param url string
 * @return array [body, code, ctype, url]
 * @usage $res=faviconFetch('https://example.com/favicon.ico');
 */
function faviconFetch($url){
	//relies on postURL returning binary bodies byte-for-byte (bug #95, fixed 2026-11-26)
	static $cache=array();
	if(isset($cache[$url])){return $cache[$url];}
	$post=postURL($url,array('-method'=>'GET','-follow'=>1,'-nossl'=>1,'-timeout'=>20,'-timeout_connect'=>10,'-user_agent'=>'Mozilla/5.0 (compatible; WaSQL Favicon Checker)'));
	$info=isset($post['curl_info']) && is_array($post['curl_info'])?$post['curl_info']:array();
	$cache[$url]=array(
		'body'=>isset($post['body'])?(string)$post['body']:'',
		'code'=>isset($info['http_code'])?(int)$info['http_code']:0,
		'ctype'=>isset($info['content_type'])?strtolower((string)$info['content_type']):'',
		'url'=>isset($info['url']) && strlen($info['url'])?$info['url']:$url
	);
	return $cache[$url];
}

//---------- begin function faviconAbsoluteUrl ----
/**
 * @describe resolve an href against the page it came from.
 * @param href string
 * @param pageurl string - final URL of the page
 * @return string absolute URL ('' for data:/unsupported)
 * @usage $abs=faviconAbsoluteUrl('/favicon.svg','https://example.com/');
 */
function faviconAbsoluteUrl($href,$pageurl){
	$href=trim(html_entity_decode((string)$href));
	if(!strlen($href)){return '';}
	if(preg_match('#^https?://#i',$href)){return $href;}
	$p=parse_url($pageurl);
	$base=$p['scheme'].'://'.$p['host'].(isset($p['port'])?':'.$p['port']:'');
	if(stringBeginsWith($href,'//')){return $p['scheme'].':'.$href;}
	if(preg_match('/^[a-z][a-z0-9+.\-]*:/i',$href)){return '';}
	if(stringBeginsWith($href,'/')){return $base.$href;}
	$dir=isset($p['path'])?preg_replace('#/[^/]*$#','/',$p['path']):'/';
	if(!strlen($dir)){$dir='/';}
	return $base.$dir.$href;
}

//---------- begin function faviconImageInfo ----
/**
 * @describe describe fetched icon bytes: kind (png/ico/svg/other), sizes, and (PNG) whether the
 *   corners are transparent.
 * @param bytes string
 * @return array ['kind','sizes'=>[ints],'transparent'=>bool]
 * @usage $info=faviconImageInfo($res['body']);
 */
function faviconImageInfo($bytes){
	$out=array('kind'=>'other','sizes'=>array(),'transparent'=>false);
	if(substr($bytes,0,4)==="\x00\x00\x01\x00"){
		$out['kind']='ico';
		$out['sizes']=faviconIcoSizes($bytes);
		return $out;
	}
	if(preg_match('/<svg[\s>]/i',substr($bytes,0,4096))){
		$out['kind']='svg';
		return $out;
	}
	$info=@getimagesizefromstring($bytes);
	if(is_array($info)){
		$out['kind']=strtolower(str_replace('image/','',$info['mime']));
		$out['sizes']=array((int)$info[0]);
		if($out['kind']=='png' && function_exists('imagecreatefromstring')){
			$im=@imagecreatefromstring($bytes);
			if($im){
				$c=imagecolorat($im,0,0);
				$alpha=($c >> 24) & 0x7F;
				$out['transparent']=$alpha > 0;
				imagedestroy($im);
			}
		}
	}
	return $out;
}

//---------- begin function faviconCheckRow ----
/**
 * @describe build one checker result row.
 * @param status string - pass|warn|fail
 * @param label string
 * @param detail string - plain text
 * @param url string - optional link
 * @return array
 * @usage $rows[]=faviconCheckRow('pass','favicon.ico','16, 32, 48 px');
 */
function faviconCheckRow($status,$label,$detail,$url=''){
	$icons=array('pass'=>'icon-mark w_success','warn'=>'icon-warning w_warning','fail'=>'icon-close w_danger');
	return array('status'=>$status,'icon'=>$icons[$status],'label'=>$label,'detail'=>$detail,'url'=>$url);
}

//---------- begin function faviconHttpNote ----
/**
 * @describe explain why a fetched asset failed: a real HTTP error, or a 200 that served the wrong thing.
 * @param code int - HTTP status
 * @param expected string - e.g. "an image"
 * @return string
 * @usage $detail=faviconHttpNote(200,'an image');
 */
function faviconHttpNote($code,$expected){
	if($code==200){return "Returns HTTP 200 but not {$expected} (probably an HTML page)";}
	if($code==0){return 'Could not connect';}
	return "Returns HTTP {$code}";
}

//---------- begin function faviconCheckUrl ----
/**
 * @describe check a live site's favicon setup the way browsers/iOS/Android will see it.
 * @param url string - any page on the site (normally the home page)
 * @return array ['url','rows'=>[check rows],'previews'=>[[label,url]],'error']
 * @usage $check=faviconCheckUrl('https://example.com');
 */
function faviconCheckUrl($url){
	$url=trim((string)$url);
	if(strlen($url) && !preg_match('#^https?://#i',$url)){$url='https://'.$url;}
	$out=array('url'=>$url,'rows'=>array(),'previews'=>array(),'error'=>'');
	$scheme=strtolower((string)parse_url($url,PHP_URL_SCHEME));
	if(!filter_var($url,FILTER_VALIDATE_URL) || !in_array($scheme,array('http','https'))){
		$out['error']='Enter a valid http(s) URL, e.g. https://example.com';
		return $out;
	}
	$page=faviconFetch($url);
	if($page['code'] < 200 || $page['code'] >= 400 || !strlen($page['body'])){
		$out['error']="Could not load {$url} (HTTP {$page['code']}).";
		return $out;
	}
	$pageurl=$page['url'];
	$out['url']=$pageurl;
	//collect <link> and <meta> tags from the head
	$dom=new DOMDocument();
	$prev=libxml_use_internal_errors(true);
	$dom->loadHTML('<?xml encoding="UTF-8">'.$page['body']);
	libxml_clear_errors();
	libxml_use_internal_errors($prev);
	$links=array();
	foreach($dom->getElementsByTagName('link') as $link){
		$rel=strtolower(trim(preg_replace('/\s+/',' ',$link->getAttribute('rel'))));
		$links[]=array('rel'=>$rel,'href'=>$link->getAttribute('href'),'sizes'=>strtolower($link->getAttribute('sizes')),'type'=>strtolower($link->getAttribute('type')));
	}
	$themecolor='';
	foreach($dom->getElementsByTagName('meta') as $meta){
		if(strtolower($meta->getAttribute('name'))=='theme-color'){$themecolor=$meta->getAttribute('content');}
	}
	//1. declared icons
	$icons=array();
	$svgicon='';
	foreach($links as $l){
		if(!in_array($l['rel'],array('icon','shortcut icon'))){continue;}
		$abs=faviconAbsoluteUrl($l['href'],$pageurl);
		if(!strlen($abs)){continue;}
		$icons[]=$abs;
		if($l['type']=='image/svg+xml' || preg_match('/\.svg(\?|$)/i',$abs)){$svgicon=$abs;}
		$res=faviconFetch($abs);
		$info=faviconImageInfo($res['body']);
		$label='&lt;link rel="'.encodeHtml($l['rel']).'"'.(strlen($l['sizes'])?' sizes="'.encodeHtml($l['sizes']).'"':'').'&gt;';
		if($res['code']!=200 || $info['kind']=='other'){
			$out['rows'][]=faviconCheckRow('fail',$label,faviconHttpNote($res['code'],'an image'),$abs);
			continue;
		}
		$detail=strtoupper($info['kind']).(count($info['sizes'])?' - '.implode(', ',$info['sizes']).' px':'');
		if(preg_match('/^(\d+)x\1$/',$l['sizes'],$m) && count($info['sizes']) && !in_array((int)$m[1],$info['sizes'])){
			$out['rows'][]=faviconCheckRow('warn',$label,"Declared {$l['sizes']} but the image is {$detail}",$abs);
		}
		else{
			$out['rows'][]=faviconCheckRow('pass',$label,$detail,$abs);
		}
		$out['previews'][]=array('label'=>$l['rel'].(strlen($l['sizes'])?" {$l['sizes']}":''),'url'=>$abs);
	}
	if(!count($icons)){
		$out['rows'][]=faviconCheckRow('warn','&lt;link rel="icon"&gt;','No icon declared in the page - browsers will fall back to /favicon.ico');
	}
	//2. /favicon.ico at the root (still requested by many crawlers, RSS readers and old browsers)
	$p=parse_url($pageurl);
	$root=$p['scheme'].'://'.$p['host'].(isset($p['port'])?':'.$p['port']:'');
	$ico=faviconFetch($root.'/favicon.ico');
	$icoinfo=faviconImageInfo($ico['body']);
	if($ico['code']==200 && $icoinfo['kind']=='ico'){
		$sizes=$icoinfo['sizes'];
		$missing=array_diff(array(16,32,48),$sizes);
		$out['rows'][]=faviconCheckRow(count($missing)?'warn':'pass','/favicon.ico','ICO - '.implode(', ',$sizes).' px'.(count($missing)?' (missing '.implode(', ',$missing).')':''),$root.'/favicon.ico');
	}
	elseif($ico['code']==200 && $icoinfo['kind']!='other'){
		$out['rows'][]=faviconCheckRow('warn','/favicon.ico','Served, but it is a '.strtoupper($icoinfo['kind']).' rather than a real ICO file',$root.'/favicon.ico');
	}
	else{
		$out['rows'][]=faviconCheckRow('fail','/favicon.ico',$ico['code']==200?'Returns HTTP 200 but not an image (probably an HTML page)':"Not found (HTTP {$ico['code']})",$root.'/favicon.ico');
	}
	//3. SVG favicon
	$out['rows'][]=strlen($svgicon)
		?faviconCheckRow('pass','SVG favicon','Present - scales crisply and can adapt to dark mode',$svgicon)
		:faviconCheckRow('warn','SVG favicon','Not declared (optional, but recommended for sharp, dark-mode aware tabs)');
	//4. apple-touch-icon
	$apple='';
	foreach($links as $l){
		if(strpos($l['rel'],'apple-touch-icon')===0){$apple=faviconAbsoluteUrl($l['href'],$pageurl);break;}
	}
	if(!strlen($apple)){
		$res=faviconFetch($root.'/apple-touch-icon.png');
		if($res['code']==200 && faviconImageInfo($res['body'])['kind']=='png'){$apple=$root.'/apple-touch-icon.png';}
	}
	if(strlen($apple)){
		$res=faviconFetch($apple);
		$info=faviconImageInfo($res['body']);
		if($res['code']!=200 || $info['kind']!='png'){
			$out['rows'][]=faviconCheckRow('fail','Apple touch icon',faviconHttpNote($res['code'],'a PNG'),$apple);
		}
		else{
			$size=isset($info['sizes'][0])?$info['sizes'][0]:0;
			$notes=array();
			if($size!=180){$notes[]="is {$size}px (180x180 recommended)";}
			if($info['transparent']){$notes[]='has a transparent background (iOS fills it with black)';}
			$out['rows'][]=faviconCheckRow(count($notes)?'warn':'pass','Apple touch icon',count($notes)?'PNG '.implode('; ',$notes):'PNG 180x180, opaque',$apple);
			$out['previews'][]=array('label'=>'apple-touch-icon','url'=>$apple);
		}
	}
	else{
		$out['rows'][]=faviconCheckRow('fail','Apple touch icon','None declared and no /apple-touch-icon.png - iOS home screens will show a page screenshot');
	}
	//5. web app manifest
	$manifesturl='';
	foreach($links as $l){
		if($l['rel']=='manifest'){$manifesturl=faviconAbsoluteUrl($l['href'],$pageurl);break;}
	}
	if(!strlen($manifesturl)){
		$out['rows'][]=faviconCheckRow('warn','Web app manifest','No <link rel="manifest"> - Android/PWA installs will use a generic icon');
	}
	else{
		$res=faviconFetch($manifesturl);
		$json=json_decode($res['body'],true);
		if($res['code']!=200 || !is_array($json)){
			$out['rows'][]=faviconCheckRow('fail','Web app manifest',faviconHttpNote($res['code'],'valid JSON'),$manifesturl);
		}
		else{
			$name=isset($json['name'])?$json['name']:(isset($json['short_name'])?$json['short_name']:'');
			$out['rows'][]=faviconCheckRow(strlen($name)?'pass':'warn','Web app manifest',strlen($name)?'Valid - name "'.$name.'"':'Valid JSON but no name/short_name',$manifesturl);
			$found=array();
			$micons=isset($json['icons']) && is_array($json['icons'])?$json['icons']:array();
			foreach($micons as $mi){
				if(!isset($mi['src'])){continue;}
				$src=faviconAbsoluteUrl($mi['src'],$res['url']);
				$r=faviconFetch($src);
				$info=faviconImageInfo($r['body']);
				$label='Manifest icon '.(isset($mi['sizes'])?$mi['sizes']:'');
				if($r['code']!=200 || $info['kind']=='other'){
					$out['rows'][]=faviconCheckRow('fail',$label,faviconHttpNote($r['code'],'an image'),$src);
					continue;
				}
				foreach($info['sizes'] as $sz){$found[]=$sz;}
				$out['rows'][]=faviconCheckRow('pass',$label,strtoupper($info['kind']).(count($info['sizes'])?' '.implode(', ',$info['sizes']).' px':'').(isset($mi['purpose'])?' - purpose: '.$mi['purpose']:''),$src);
				$out['previews'][]=array('label'=>trim($label),'url'=>$src);
			}
			$missing=array_diff(array(192,512),$found);
			if(count($missing)){
				$out['rows'][]=faviconCheckRow('warn','Manifest icon sizes','Missing '.implode(' and ',$missing).'px (Android needs 192 and 512)');
			}
		}
	}
	//6. theme color
	$out['rows'][]=strlen($themecolor)
		?faviconCheckRow('pass','theme-color',$themecolor)
		:faviconCheckRow('warn','theme-color','No <meta name="theme-color"> (optional - tints the mobile browser bar)');
	return $out;
}
?>
