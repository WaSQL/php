<?php
/*
	Libraries controller (thin): route on $_REQUEST['func'].
	  - default (no func) : register form + the lists (view: default)
	  - func=search       : find libraries by name, or go straight to the preview for a link (AJAX, view: search or lookup)
	  - func=lookup       : preview a library, or list its files to choose from (AJAX, view: lookup)
	  - func=save         : download and store a library (AJAX, view: list)
	  - func=update, rollback, remove : change one registered library (AJAX, view: list)
	  - func=install      : use a newer version of a shipped library on this site (AJAX, view: list)
	  - func=check        : check for new versions and known vulnerabilities (AJAX, view: list)
	Everything except the default page needs an admin, a POST and the session token.
	All the real work lives in extras_functions.php.
*/
	$message='';
	$error='';
	$func=strtolower(isset($_REQUEST['func'])?$_REQUEST['func']:'');
	if(!isAdmin()){
		setView('no_access',1);
		return;
	}
	if(strlen($func) && !extrasTokenOk()){
		$error='This page is out of date. Reload it and try again.';
		$func='denied';
	}
	switch($func){
		case 'search':
			$search=extrasSearch($_REQUEST);
			if(isset($search['lookup'])){
				$lookup=extrasLookup($search['lookup']);
				setView('lookup',1);
				return;
			}
			setView('search',1);
			return;
		break;
		case 'lookup':
			$lookup=extrasLookup($_REQUEST);
			setView('lookup',1);
			return;
		break;
		case 'save':
			$error=extrasSave($_REQUEST);
			if(!strlen($error)){$message='Saved. The site is using it now.';}
		break;
		case 'update':
			$error=extrasUpdate($_REQUEST['lib_id'] ?? 0);
			if(!strlen($error)){$message='Updated. The old version is kept in case you need to roll back.';}
		break;
		case 'install':
			$error=extrasInstall($_REQUEST['lib_id'] ?? -1,$_REQUEST['lib_version'] ?? '');
			if(!strlen($error)){$message='This site is using the new version now. Remove puts the shipped copy back.';}
		break;
		case 'rollback':
			$error=extrasRollback($_REQUEST['lib_id'] ?? 0);
			if(!strlen($error)){$message='Rolled back.';}
		break;
		case 'remove':
			$error=extrasRemove($_REQUEST['lib_id'] ?? 0);
			if(!strlen($error)){$message='Removed.';}
		break;
		case 'check':
			extrasCheckAll(!empty($_REQUEST['force']));
			if(!empty($_REQUEST['force'])){$message='Check finished.';}
		break;
	}
	$data=array(
		'message'=>$message,
		'error'=>$error,
		'panels'=>extrasPanels(extrasRegistered(),extrasShipped(),extrasUnpinnedUrls())
	);
	if(strlen($func)){
		setView('list',1);
		return;
	}
	$known=extrasKnown();
	setView('default');
?>
