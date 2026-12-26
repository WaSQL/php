<?php
/*
	wasql_extras.php - copies the shipped libraries that are being removed from WaSQL into the sites that use them.
	Run it on every server BEFORE pulling the release that deletes them. Each site gets the exact file it uses
	now, stored in its own _extras table, so nothing changes on the site. See ?_menu=extras in the backend.

	Usage:
	  php wasql_extras.php                    show what would be copied, for every site in config.xml
	  php wasql_extras.php --apply            copy them
	  php wasql_extras.php --host=site.com    just this host (repeat for more)

	Run it as a user that can read config.xml. Running it again is safe: libraries a site already has are skipped.
	Exit codes: 0 = fine, 1 = something needs attention (listed), 2 = usage error.
*/
if(PHP_SAPI!=='cli'){echo "CLI only\n";exit(2);}
$apply=false;
$one='';
$hosts=array();
foreach(array_slice($argv,1) as $arg){
	if($arg=='--apply'){$apply=true;}
	elseif(preg_match('/^--host=(.+)$/',$arg,$m)){$hosts[]=strtolower($m[1]);}
	elseif(preg_match('/^--one=(.+)$/',$arg,$m)){$one=strtolower($m[1]);}
	elseif(in_array($arg,array('-h','--help'))){echo preg_replace('/^.*?Usage:/s','Usage:',substr(file_get_contents(__FILE__),0,1100)),"\n";exit(0);}
	else{fwrite(STDERR,"unknown option {$arg}\n");exit(2);}
}
error_reporting(E_ERROR|E_PARSE);
$_SERVER['HTTP_HOST']=$_SERVER['SERVER_NAME']=strlen($one)?$one:'localhost';
$php=__DIR__.'/php';
chdir($php);
include_once("{$php}/common.php");
global $CONFIG;
global $ALLCONFIG;
include_once("{$php}/config.php");

//no --one: run every site in its own process, since a process can only load one site's config
if(!strlen($one)){
	$seen=array();
	$bad=0;
	foreach((array)$ALLCONFIG as $name=>$config){
		$name=strtolower($name);
		if(count($hosts) && !in_array($name,$hosts)){continue;}
		if(empty($config['dbname'])){continue;}
		//several hosts can share one database
		$key=strtolower(($config['dbhost'] ?? '').'|'.$config['dbname']);
		if(isset($seen[$key])){echo "== {$name}: same database as {$seen[$key]}\n";continue;}
		$seen[$key]=$name;
		echo "== {$name}\n";
		passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg("--one={$name}").($apply?' --apply':''),$code);
		if($code!=0){
			$bad++;
			echo "  NEEDS ATTENTION\n";
		}
	}
	foreach(array_diff($hosts,array_map('strtolower',array_keys((array)$ALLCONFIG))) as $name){
		$bad++;
		echo "== {$name}: not in config.xml\n";
	}
	if(!count($seen)){echo "No sites found.\n";$bad++;}
	echo $apply?"\nDone.":"\nNothing was changed. Add --apply to copy them.",$bad?" {$bad} need attention.\n":"\n";
	exit($bad?1:0);
}

//one site
$finished=false;
register_shutdown_function(function() use (&$finished){
	//core exits with code 0 when it can't connect
	if(!$finished){echo "  stopped before it finished\n";exit(1);}
});
foreach(array('wasql','database','schema','user') as $file){include_once("{$php}/{$file}.php");}
include_once("{$php}/admin/extras_functions.php");
$code=extrasAdopt($apply);
$finished=true;
exit($code);
