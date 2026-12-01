<?php
/*
	Favicon Generator controller (thin): route on $_REQUEST['func'].
	  - default (no func) : the generator UI (view: default)
	  - func=generate     : validate posted PNGs/SVG, build the set (AJAX, view: result)
	  - func=install      : copy a generated set into this site's web root (AJAX, view: install_result)
	  - func=download     : zip the set and push it (plain navigation, exits)
	  - func=file         : stream one file of the set (plain navigation, exits)
	  - func=check        : check a live URL's favicons (AJAX, view: check_result)
	All the real work lives in favicon_functions.php.
*/
	switch(strtolower(isset($_REQUEST['func'])?$_REQUEST['func']:'')){
		case 'generate':
			$favicon=faviconGenerate();
			//"Generate & Install to this site" button: install the new set in the same request
			if(!isset($favicon['error']) && !empty($_REQUEST['install'])){
				$favicon['install']=faviconInstall($favicon['token']);
			}
			setView('result',1);
		break;
		case 'install':
			$install=faviconInstall(isset($_REQUEST['token'])?$_REQUEST['token']:'');
			setView('install_result',1);
		break;
		case 'download':
			faviconDownloadZip(isset($_REQUEST['token'])?$_REQUEST['token']:'');
		break;
		case 'file':
			faviconPushOne(isset($_REQUEST['token'])?$_REQUEST['token']:'',isset($_REQUEST['name'])?$_REQUEST['name']:'');
		break;
		case 'check':
			session_write_close();
			$check=faviconCheckUrl(isset($_REQUEST['url'])?$_REQUEST['url']:'');
			setView('check_result',1);
		break;
		default:
			$host=faviconHost();
			$siteurl=(isset($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS'])!='off'?'https':'http').'://'.$_SERVER['HTTP_HOST'];
			$installdir=faviconInstallDir('/');
			$existing=faviconExistingFiles($installdir);
			setView('default');
		break;
	}
?>
