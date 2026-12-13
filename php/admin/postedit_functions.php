<?php

/**
* Suggests a postedit.xml alias for a hostname
*	dev.clickbooks.us, clickbooks.us (live)     => clickbooks, clickbooks-live
*	dev-shipshape.wasql.us                      => shipshape
*	mic.byuward.us                              => mic
*	stage.example.com, qa-example.domain.net    => example-stage, example-qa
*	localhost, share.local, 10.0.1.54           => unchanged
* @param string $host - hostname, with or without a port
* @return string alias
*/
function posteditHostAlias($host){
	//remove the port and anything that is not valid in a hostname
	$host=strtolower(preg_replace('/:[0-9]*$/','',trim($host)));
	$host=preg_replace('/[^a-z0-9\.\-\_]/','',$host);
	//IP addresses and .local names stay as they are
	if(preg_match('/^[0-9\.]+$/',$host) || preg_match('/\.local$/',$host)){return $host;}
	$parts=explode('.',$host);
	if(count($parts) > 1 && $parts[0]=='www'){array_shift($parts);}
	if(count($parts)==1){return $parts[0];}
	$sub=$parts[0];
	//dev.{site}.{tld}
	if($sub=='dev'){return $parts[1];}
	//stage.{site}.{tld}
	if($sub=='stage' || $sub=='qa'){return "{$parts[1]}-{$sub}";}
	//{site}.{tld} is a live site
	if(count($parts)==2){return "{$sub}-live";}
	//subdomains: dev-{site} => {site}, stage-{site} => {site}-stage, {site} => {site}
	$words=explode('-',$sub);
	$suffix='';
	foreach($words as $i=>$word){
		if($word=='dev'){unset($words[$i]);}
		elseif($word=='stage' || $word=='qa'){
			$suffix="-{$word}";
			unset($words[$i]);
		}
	}
	return implode('-',$words).$suffix;
}
?>
