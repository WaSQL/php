<?php
function logsGetLogs($includes=array(),$excludes=array()){
	global $CONFIG;
	$logs=array();
	$rowcount=isset($CONFIG['logs_rowcount'])?(int)$CONFIG['logs_rowcount']:500;
	$tempdir=getWasqlPath('php/temp');
	foreach($CONFIG as $k=>$v){
		$lk=strtolower($k);
		if(strtolower($k)=='logs_rowcount'){continue;}
		if(strtolower($k)=='logs_refresh'){continue;}

		if(preg_match('/^logs\_(.+)$/is',$k,$m)){
			if(!is_file($v)){
				echo "Logs File error for {$k}  - no such file or no access: {$v}<br>";
				continue;
			}
			$fname=getFileName($v);
			$aname="{$tempdir}/{$fname}";
			if(!is_file($aname)){
				echo "Logs File error for {$k} - cron must not be running: {$aname}<br>";
				continue;
			}
			$results=getFileContents($aname);
			$lines=preg_split('/[\r\n]+/',$results);
			$lines=array_reverse($lines);
			foreach($lines as $i=>$line){
				if(count($includes)){
					$found=0;
					foreach($includes as $include){
						if(stringContains($line,$include)){
							$found+=1;
						}
					}
					if($found==0){
						unset($lines[$i]);
						continue;
					}
				}
				if(count($excludes)){
					$found=0;
					foreach($excludes as $exclude){
						if(stringContains($line,$exclude)){
							$found+=1;
						}
					}
					if($found!=0){
						unset($lines[$i]);
						continue;
					}
				}
				$flag='';
				if(stringContains($line,'fatal errror:') || stringContains($line,':fatal')){
					$flag='<span class="icon-circle w_danger w_blink"></span> ';
				}
				elseif(stringContains($line,'warning:') || stringContains($line,':warn')){
					$flag='<span class="icon-circle w_warning"></span> ';
				}
				elseif(stringContains($line,'error:') || stringContains($line,':error')){
					$flag='<span class="icon-circle w_danger"></span> ';
				}
				elseif(stringContains($line,'notice:') || stringContains($line,':notice')){
					$flag='<span class="icon-circle w_info"></span> ';
				}
				$lines[$i]="<div style=\"padding:2px;margin-bottom:3px;\">{$flag}{$line}</div>";
			}
			//echo $v.printValue($out);exit;
			$logs[$lk]=array(
				'name'=>$m[1],
				'file'=>$aname,
				'mtime'=>filemtime($aname),
				'key'=>$lk,
				'tail'=>implode(PHP_EOL,$lines)
			);
			$logs[$lk]['age']=time()-$logs[$lk]['mtime'];
			$logs[$lk]['age_verbose']=verboseTime($logs[$lk]['age']);
		}
	}
	return $logs;
}
//==================== User Log viewer (func=userlog) ====================
//---------- begin function logsUserLogLoad ----
/**
* @describe parses logs/user.log into classified entries (oldest first). Consecutive duplicate
*	lines (same message within 2 seconds) are collapsed into one entry with a count, multi-line
*	detail blocks (printValue dumps, SQL) are attached to the entry above them and redacted.
*	Cached for the rest of the request.
* @return array - ['exists'=>bool,'file'=>string,'size'=>int,'mtime'=>int,'raw_lines'=>int,'entries'=>array]
*	each entry: ts,when,type(passed|failed|error|logout|trace),method,user,msg,reason,detail,count
* @usage $userlog=logsUserLogLoad();
*/
function logsUserLogLoad(){
	static $cache=null;
	if(is_array($cache)){return $cache;}
	$file=getWaSQLPath('logs').'/user.log';
	$out=array('exists'=>is_file($file),'file'=>$file,'size'=>0,'mtime'=>0,'raw_lines'=>0,'entries'=>array());
	if(!$out['exists'] || !($fh=fopen($file,'r'))){
		$out['exists']=false;
		$cache=$out;
		return $out;
	}
	$out['size']=filesize($file);
	$out['mtime']=filemtime($file);
	$entries=array();
	$state=array('clock'=>array(),'lastreq'=>null,'reason'=>null);
	$cur=null;
	while(($line=fgets($fh))!==false){
		$out['raw_lines']++;
		$line=rtrim($line,"\r\n");
		if(preg_match('/^time:(\d{4}-\d{2}-\d{2}) (\d{1,2}):(\d{2}):(\d{2}),\s?(.*)$/',$line,$m)){
			if(is_array($cur)){logsUserLogFinish($entries,$state,$cur);}
			$ts=logsUserLogTime($m[1],(int)$m[2],(int)$m[3],(int)$m[4],$state['clock']);
			$msg=trim($m[5]);
			$ip='';
			//current cores prefix the message with the client IP
			if(preg_match('/^ip:([0-9a-f\.\:]+),\s*(.*)$/is',$msg,$p)){
				$ip=$p[1];
				$msg=trim($p[2]);
			}
			$cur=array('ts'=>$ts,'ip'=>$ip,'msg'=>$msg,'detail'=>'');
		}
		elseif(is_array($cur) && strlen(trim($line))){
			if(strlen($cur['detail']) < 6000){$cur['detail'].=$line.PHP_EOL;}
		}
	}
	if(is_array($cur)){logsUserLogFinish($entries,$state,$cur);}
	fclose($fh);
	$out['entries']=$entries;
	$cache=$out;
	return $out;
}
//---------- begin function logsUserLogTime ----
/**
* @describe converts a user.log timestamp to a unix time. Older cores wrote the hour with date('h')
*	(12-hour, no AM/PM), so within each date the hour is assumed AM until the clock jumps
*	backwards (11:59 -> 12:09), then PM. Hours above 12 mean the date is already 24-hour.
* @param date string - Y-m-d
* @param h int - hour as written
* @param i int - minutes
* @param s int - seconds
* @param clock array - per-date state, passed by reference
* @return int unix timestamp
* @usage $ts=logsUserLogTime('2026-11-20',1,9,19,$clock);
*/
function logsUserLogTime($date,$h,$i,$s,&$clock){
	if(!isset($clock[$date])){$clock[$date]=array('pm'=>false,'h24'=>false,'last'=>0);}
	$c=&$clock[$date];
	if($h > 12){$c['h24']=true;}
	if($c['h24']){
		$hh=$h;
	}
	else{
		$hh=($h % 12)+($c['pm']?12:0);
		$secs=$hh*3600+$i*60+$s;
		if(!$c['pm'] && $secs < $c['last']-600){
			$c['pm']=true;
			$hh+=12;
		}
	}
	$secs=$hh*3600+$i*60+$s;
	if($secs > $c['last']){$c['last']=$secs;}
	return strtotime($date)+$secs;
}
//---------- begin function logsUserLogFinish ----
/**
* @describe classifies a parsed entry, fills in a missing user from its detail block or the LDAP
*	request just before it, links an LDAP failure reason to the "Auth failed" line that follows it,
*	collapses duplicates, and appends it to $entries
* @param entries array - by reference
* @param state array - by reference (lastreq/reason carry-over)
* @param cur array - ts,msg,detail
* @return void
*/
function logsUserLogFinish(&$entries,&$state,$cur){
	$cur['detail']=logsUserLogRedact($cur['detail']);
	$c=logsUserLogClassify($cur['msg']);
	$cur=array_merge($cur,$c);
	if(!strlen($cur['user']) && preg_match('/"-username":\s*"([^"]*)"/',$cur['detail'],$m)){
		$cur['user']=$m[1];
	}
	if(!strlen($cur['user']) && is_array($state['lastreq']) && $cur['ts']-$state['lastreq']['ts'] <= 5){
		$cur['user']=$state['lastreq']['user'];
	}
	if(stringBeginsWith($cur['msg'],'LDAP Auth Request')){
		$state['lastreq']=array('user'=>$cur['user'],'ts'=>$cur['ts']);
	}
	if(strlen($cur['reason']) && $cur['type']!='failed'){
		$state['reason']=array('user'=>strtolower($cur['user']),'reason'=>$cur['reason'],'ts'=>$cur['ts']);
	}
	elseif($cur['type']=='failed' && !strlen($cur['reason']) && is_array($state['reason'])
		&& $state['reason']['user']==strtolower($cur['user']) && $cur['ts']-$state['reason']['ts'] <= 5){
		$cur['reason']=$state['reason']['reason'];
		$state['reason']=null;
	}
	if($cur['type']=='failed' && !strlen($cur['reason'])){
		$defaults=array(
			'Auth code'=>'Invalid or expired _auth token',
			'Apikey'=>'Invalid apikey, or user inactive',
			'Session'=>'Invalid or expired session code',
			'Temp'=>'Invalid or expired temp code'
		);
		if(isset($defaults[$cur['method']])){$cur['reason']=$defaults[$cur['method']];}
	}
	//token/API auths (Auth code, Apikey, Session, Temp) happen on every request - only the rest are people signing in
	$cur['interactive']=in_array($cur['method'],array('LDAP','Okta','Username','Email','Phone'));
	$n=count($entries);
	if($n && !strlen($cur['detail']) && !strlen($entries[$n-1]['detail'])
		&& $entries[$n-1]['msg']===$cur['msg'] && $entries[$n-1]['ip']===$cur['ip'] && $cur['ts']-$entries[$n-1]['ts'] <= 2){
		$entries[$n-1]['count']++;
		return;
	}
	$cur['when']=date('Y-m-d H:i:s',$cur['ts']);
	$cur['count']=1;
	$entries[]=$cur;
}
//---------- begin function logsUserLogClassify ----
/**
* @describe classifies one user.log message
* @param msg string
* @return array - type (passed|failed|error|logout|trace), method, user, reason
* @usage $c=logsUserLogClassify('LDAP Auth failed for user bob');
*/
function logsUserLogClassify($msg){
	$r=array('type'=>'trace','method'=>'','user'=>'','reason'=>'');
	if(preg_match('/^userLogout\s*-\s*(.*)$/i',$msg,$m)){
		$r['type']='logout';
		$r['user']=trim($m[1]);
	}
	elseif(preg_match('/^(?:(\w+)\s+)?Auth passed for user\s*(.*)$/i',$msg,$m)){
		$r['type']='passed';
		$r['method']=logsUserLogMethodName($m[1]);
		$r['user']=trim($m[2]);
	}
	elseif(preg_match('/^(?:(\w+)\s+)?Auth failed(?::\s*(.*)|\s+for user\s*(.*))?$/i',$msg,$m)){
		$r['type']='failed';
		$r['method']=logsUserLogMethodName($m[1]);
		$r['user']=isset($m[3])?trim($m[3]):'';
		$r['reason']=isset($m[2])?trim($m[2]):'';
	}
	elseif(preg_match('/^LDAP Auth Request from\s*(.*)$/i',$msg,$m)){
		$r['method']='LDAP';
		$r['user']=trim($m[1]);
	}
	elseif(preg_match('/^--\s*(\S+)\s+is an admin/i',$msg,$m)){
		$r['user']=$m[1];
	}
	elseif(preg_match('/^user(?:Decode)?(LDAP|Okta|Apikey|Email|Phone|Username|Temp|Session)?\w*\s+(.*)$/i',$msg,$m)){
		$r['method']=logsUserLogMethodName($m[1]);
		$rest=$m[2];
		if(preg_match('/^passed for (\S+?)\.?(\s|$)/i',$rest,$p)){
			$r['user']=$p[1];
		}
		elseif(preg_match('/\bFailed\b\s*[\.\-]?\s*(.*)$/s',$rest,$f)){
			$why=trim($f[1]);
			//current format: "... Failed for {user}: {reason}" (older cores: "... Failed.{reason}")
			if(preg_match('/^for\s+(.+?)(?::\s+(.*))?$/is',$why,$u)){
				$r['user']=trim($u[1]);
				$why=isset($u[2])?trim($u[2]):'';
			}
			if(strlen($why)){
				$r['reason']=logsUserLogReason($why);
				//a wrong password is reported again by the "Auth failed" line - only real faults are errors
				if(!preg_match('/Err:49|Invalid credentials/i',$why)){$r['type']='error';}
			}
		}
	}
	elseif(preg_match('/\b(fail|failed|error)\b/i',$msg)){
		$r['type']='error';
		$r['reason']=logsUserLogReason($msg);
	}
	return $r;
}
//---------- begin function logsUserLogMethodName ----
/**
* @describe normalizes an auth method prefix (Apikey, LDAP, OKTA...) - a bare "Auth" line is an _auth code login
* @param prefix string
* @return string
*/
function logsUserLogMethodName($prefix){
	$map=array('apikey'=>'Apikey','okta'=>'Okta','temp'=>'Temp','session'=>'Session','ldap'=>'LDAP','username'=>'Username','email'=>'Email','phone'=>'Phone');
	$k=strtolower(trim((string)$prefix));
	if(!strlen($k)){return 'Auth code';}
	return isset($map[$k])?$map[$k]:ucfirst($k);
}
//---------- begin function logsUserLogReason ----
/**
* @describe shortens a failure message to a groupable reason: drops trailing SQL and dots, maps
*	LDAP error 49 to "Invalid credentials (wrong username or password)"
* @param text string
* @return string
*/
function logsUserLogReason($text){
	$text=trim(preg_replace('/:\s*(INSERT|UPDATE|SELECT|DELETE|REPLACE)\b.*$/is','',$text));
	$text=trim(preg_replace('/\s*\.+\s*$/','',$text));
	if(preg_match('/Err:49|Invalid credentials/i',$text)){return 'Invalid credentials (wrong username or password)';}
	if(preg_match('/Err:-1\b|Can.t contact LDAP/i',$text)){return "Can't contact LDAP server";}
	if(preg_match('/Timed out|Err:-5\b/i',$text)){return 'LDAP server timed out';}
	return commonStrlen($text) > 160?substr($text,0,160).'...':$text;
}
//---------- begin function logsUserLogRedact ----
/**
* @describe strips HTML from a detail block and masks passwords - including the password value inside
*	a logged INSERT ... VALUES (...) statement, which older cores write on an LDAP addDBRecord failure
* @param text string
* @return string
*/
function logsUserLogRedact($text){
	if(!strlen($text)){return '';}
	$text=trim(html_entity_decode(strip_tags($text),ENT_QUOTES));
	$text=preg_replace('/("-?password"\s*:\s*")[^"]*"/i','$1********"',$text);
	$text=preg_replace("/(`?password`?\s*=\s*)'[^']*'/i","$1'********'",$text);
	$text=preg_replace_callback('/\(([^()]*)\)\s*VALUES\s*\((.*?)\)(?=\s*(AS\s+new|ON\s+DUPLICATE|;|$))/is',function($m){
		$cols=array_map(function($c){return strtolower(trim($c," `\t\r\n"));},explode(',',$m[1]));
		$idx=array_search('password',$cols);
		if($idx===false){return $m[0];}
		$vals=str_getcsv($m[2],',',"'","\\");
		if(count($vals)==count($cols) && strlen(trim($vals[$idx]))){
			$masked=str_replace("'".$vals[$idx]."'","'********'",$m[0]);
			if($masked!==$m[0]){return $masked;}
		}
		return '('.$m[1].') VALUES (...redacted...)';
	},$text);
	return $text;
}
//---------- begin function logsUserLogKnownUsers ----
/**
* @describe lowercase username => active flag for every _users record, so the viewer can flag
*	failed logins for usernames that do not exist
* @return array
*/
function logsUserLogKnownUsers(){
	static $known=null;
	if(is_array($known)){return $known;}
	$known=array();
	$recs=getDBRecords(array('-query'=>"select username,active from _users"));
	if(is_array($recs)){
		foreach($recs as $rec){
			$known[strtolower((string)$rec['username'])]=(int)$rec['active'];
		}
	}
	return $known;
}
//---------- begin function logsUserLogStats ----
/**
* @describe overview numbers: totals, last-24h counts, per-method and per-day breakdowns, and the
*	usernames failing most over the last 7 days
* @param userlog array - from logsUserLogLoad()
* @return array
* @usage $stats=logsUserLogStats($userlog);
*/
function logsUserLogStats($userlog){
	$now=time();
	$s=array(
		'passed'=>0,'token'=>0,'failed'=>0,'errors'=>0,'logouts'=>0,
		'passed_24'=>0,'token_24'=>0,'failed_24'=>0,'errors_24'=>0,
		'users'=>array(),'users_24'=>array(),
		'first'=>'','last'=>'','methods'=>array(),'days'=>array(),'topfail'=>array()
	);
	for($d=13;$d>=0;$d--){
		$key=date('Y-m-d',$now-$d*86400);
		$s['days'][$key]=array('day'=>date('D M j',strtotime($key)),'passed'=>0,'token'=>0,'failed'=>0,'errors'=>0,'users'=>array());
	}
	$fail7=array();
	foreach($userlog['entries'] as $e){
		if($s['first']===''){$s['first']=$e['when'];}
		$s['last']=$e['when'];
		$recent=($now-$e['ts']) <= 86400;
		$day=substr($e['when'],0,10);
		$lu=strtolower($e['user']);
		switch($e['type']){
			case 'passed':
				if(strlen($lu)){$s['users'][$lu]=1;}
				if($recent && strlen($lu)){$s['users_24'][$lu]=1;}
				if(isset($s['days'][$day]) && strlen($lu)){$s['days'][$day]['users'][$lu]=1;}
				if($e['interactive']){
					$s['passed']++;
					if($recent){$s['passed_24']++;}
					if(isset($s['days'][$day])){$s['days'][$day]['passed']++;}
				}
				else{
					$s['token']+=$e['count'];
					if($recent){$s['token_24']+=$e['count'];}
					if(isset($s['days'][$day])){$s['days'][$day]['token']+=$e['count'];}
				}
				if(!isset($s['methods'][$e['method']])){$s['methods'][$e['method']]=array('method'=>$e['method'],'passed'=>0,'failed'=>0);}
				$s['methods'][$e['method']]['passed']+=$e['count'];
			break;
			case 'failed':
				$s['failed']++;
				if($recent){$s['failed_24']++;}
				if(isset($s['days'][$day])){$s['days'][$day]['failed']++;}
				if(!isset($s['methods'][$e['method']])){$s['methods'][$e['method']]=array('method'=>$e['method'],'passed'=>0,'failed'=>0);}
				$s['methods'][$e['method']]['failed']+=$e['count'];
				if(($now-$e['ts']) <= 7*86400){
					$k=strlen($lu)?$lu:'(blank)';
					if(!isset($fail7[$k])){$fail7[$k]=array('user'=>strlen($e['user'])?$e['user']:'(blank)','attempts'=>0,'last'=>'','reason'=>'');}
					$fail7[$k]['attempts']++;
					$fail7[$k]['last']=$e['when'];
					if(strlen($e['reason'])){$fail7[$k]['reason']=$e['reason'];}
				}
			break;
			case 'error':
				$s['errors']++;
				if($recent){$s['errors_24']++;}
				if(isset($s['days'][$day])){$s['days'][$day]['errors']++;}
			break;
			case 'logout':
				$s['logouts']++;
			break;
		}
	}
	$s['users']=count($s['users']);
	$s['users_24']=count($s['users_24']);
	foreach($s['days'] as $k=>$d){$s['days'][$k]['users']=count($d['users']);}
	$s['days']=array_reverse(array_values($s['days']));
	$s['methods']=array_values($s['methods']);
	usort($s['methods'],function($a,$b){return ($b['passed']+$b['failed'])-($a['passed']+$a['failed']);});
	usort($fail7,function($a,$b){return $b['attempts']-$a['attempts'];});
	$s['topfail']=array_slice($fail7,0,10);
	$s['failing_now']=0;
	$s['failing_now']=count(logsUserLogUnresolved(logsUserLogFailures($userlog)));
	return $s;
}
//---------- begin function logsUserLogUsers ----
/**
* @describe one row per username seen in the log: successful/failed logins, last of each, methods
*	used, and whether the user's most recent attempt failed
* @param userlog array - from logsUserLogLoad()
* @param q string - optional substring filter on username
* @return array rows sorted by last activity, newest first
*/
function logsUserLogUsers($userlog,$q=''){
	$known=logsUserLogKnownUsers();
	$users=array();
	$q=strtolower(trim($q));
	foreach($userlog['entries'] as $e){
		if(!in_array($e['type'],array('passed','failed','logout')) || !strlen($e['user'])){continue;}
		$lu=strtolower($e['user']);
		if(strlen($q) && strpos($lu,$q)===false){continue;}
		if(!isset($users[$lu])){
			$users[$lu]=array('user'=>$e['user'],'passed'=>0,'failed'=>0,'last_pass'=>'','last_fail'=>'','last'=>'','methods'=>array(),'reason'=>'');
		}
		$u=&$users[$lu];
		$u['last']=$e['when'];
		if($e['type']=='passed'){
			$u['passed']++;
			$u['last_pass']=$e['when'];
			$u['methods'][$e['method']]=1;
		}
		elseif($e['type']=='failed'){
			$u['failed']++;
			$u['last_fail']=$e['when'];
			if(strlen($e['reason'])){$u['reason']=$e['reason'];}
		}
		unset($u);
	}
	foreach($users as $lu=>$u){
		$users[$lu]['methods']=implode(', ',array_keys($u['methods']));
		$users[$lu]['last_pass']=strlen($u['last_pass'])?$u['last_pass']:'-';
		$users[$lu]['last_fail']=strlen($u['last_fail'])?$u['last_fail']:'-';
		$failing=strlen($u['last_fail']) && $u['last_fail'] > $u['last_pass'];
		$users[$lu]['status']=$failing?'Last attempt failed':'OK';
		$users[$lu]['status_class']=$failing?'is-danger':'is-success';
		$users[$lu]['account']=isset($known[$lu])?($known[$lu]?'active':'inactive'):'not in _users';
	}
	usort($users,function($a,$b){return strcmp($b['last'],$a['last']);});
	return $users;
}
//---------- begin function logsUserLogFailures ----
/**
* @describe failed logins grouped by username, with the likely cause: reason from the LDAP bind, whether
*	the username exists, email-style or spaced usernames, a repeating (scripted) failure, and whether
*	the user later logged in successfully
* @param userlog array - from logsUserLogLoad()
* @return array rows sorted by last attempt, newest first
*/
function logsUserLogFailures($userlog){
	static $cache=null;
	if(is_array($cache)){return $cache;}
	$known=logsUserLogKnownUsers();
	$now=time();
	$rows=array();
	$lastpass=array();
	foreach($userlog['entries'] as $e){
		$lu=strtolower($e['user']);
		if($e['type']=='passed'){$lastpass[$lu]=$e['when'];continue;}
		if($e['type']!='failed'){continue;}
		$k=strlen($lu)?$lu:'(blank)';
		if(!isset($rows[$k])){
			$rows[$k]=array('user'=>strlen($e['user'])?$e['user']:'(blank)','attempts'=>0,'attempts_24'=>0,'first'=>$e['when'],'last'=>'','methods'=>array(),'reasons'=>array(),'ips'=>array());
		}
		$rows[$k]['attempts']+=$e['count'];
		if(($now-$e['ts']) <= 86400){$rows[$k]['attempts_24']+=$e['count'];}
		$rows[$k]['last']=$e['when'];
		$rows[$k]['methods'][$e['method']]=1;
		if(strlen($e['ip'])){$rows[$k]['ips'][$e['ip']]=1;}
		$reason=strlen($e['reason'])?$e['reason']:'(no reason logged)';
		$rows[$k]['reasons'][$reason]=isset($rows[$k]['reasons'][$reason])?$rows[$k]['reasons'][$reason]+1:1;
	}
	foreach($rows as $k=>$r){
		$hints=array();
		$recovered=isset($lastpass[$k]) && $lastpass[$k] >= $r['last'];
		if($k=='(blank)'){$hints[]='no username sent';}
		elseif(!isset($known[$k])){$hints[]='not in _users';}
		elseif(!$known[$k]){$hints[]='inactive account';}
		if(strpos($k,'@')!==false){$hints[]='typed an email address';}
		if(strpos(trim($k),' ')!==false){$hints[]='contains a space';}
		if($r['attempts_24'] >= 6 && !$recovered){$hints[]='repeating - likely a script or service with a bad credential';}
		arsort($r['reasons']);
		$reasons=array();
		foreach($r['reasons'] as $reason=>$cnt){$reasons[]=$reason.($cnt>1?" ({$cnt})":'');}
		$rows[$k]['methods']=implode(', ',array_keys($r['methods']));
		$rows[$k]['reasons']=implode('; ',$reasons);
		$ips=array_keys($r['ips']);
		$rows[$k]['ips']=count($ips)?implode(', ',array_slice($ips,0,5)).(count($ips)>5?' +'.(count($ips)-5).' more':''):'-';
		$rows[$k]['hints']=implode('; ',$hints);
		$rows[$k]['recovered']=$recovered;
		$rows[$k]['status']=$recovered?('Logged in '.$lastpass[$k]):'Not resolved';
		$rows[$k]['status_class']=$recovered?'is-success':'is-danger';
	}
	usort($rows,function($a,$b){return strcmp($b['last'],$a['last']);});
	$cache=$rows;
	return $rows;
}
//---------- begin function logsUserLogUnresolved ----
/**
* @describe narrows logsUserLogFailures() rows to the "Still failing" set: no successful login since the
*	last failure, and that failure was within the last 7 days (older ones are history, not actionable)
* @param failures array - from logsUserLogFailures()
* @return array
* @usage $failing=logsUserLogUnresolved(logsUserLogFailures($userlog));
*/
function logsUserLogUnresolved($failures){
	$since=date('Y-m-d H:i:s',time()-7*86400);
	$rows=array();
	foreach($failures as $f){
		if(!$f['recovered'] && $f['last'] >= $since){$rows[]=$f;}
	}
	return $rows;
}
//---------- begin function logsUserLogErrors ----
/**
* @describe system-side failures (LDAP timeouts, user upsert failures, ...) grouped by reason, with the
*	users affected and the most recent detail block
* @param userlog array - from logsUserLogLoad()
* @return array rows sorted by last occurrence, newest first
*/
function logsUserLogErrors($userlog){
	$rows=array();
	foreach($userlog['entries'] as $e){
		if($e['type']!='error'){continue;}
		$k=strlen($e['reason'])?$e['reason']:$e['msg'];
		if(!isset($rows[$k])){
			$rows[$k]=array('reason'=>$k,'count'=>0,'first'=>$e['when'],'last'=>'','users'=>array(),'detail'=>'');
		}
		$rows[$k]['count']+=$e['count'];
		$rows[$k]['last']=$e['when'];
		if(strlen($e['user'])){$rows[$k]['users'][strtolower($e['user'])]=$e['user'];}
		if(strlen($e['detail'])){$rows[$k]['detail']=$e['detail'];}
	}
	foreach($rows as $k=>$r){
		$users=array_values($r['users']);
		$rows[$k]['users']=implode(', ',array_slice($users,0,8)).(count($users)>8?' +'.(count($users)-8).' more':'');
	}
	usort($rows,function($a,$b){return strcmp($b['last'],$a['last']);});
	return $rows;
}
//---------- begin function logsUserLogFilters ----
/**
* @describe reads the search form from $_REQUEST with defaults
* @return array q,user,type,method,from,to,trace,limit
*/
function logsUserLogFilters(){
	$f=array();
	foreach(array('q','user','type','method','from','to') as $k){
		$f[$k]=isset($_REQUEST[$k])?trim((string)$_REQUEST[$k]):'';
	}
	if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$f['from'])){$f['from']='';}
	if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$f['to'])){$f['to']='';}
	$f['trace']=!empty($_REQUEST['trace'])?1:0;
	$f['limit']=isset($_REQUEST['limit']) && isNum($_REQUEST['limit'])?(int)$_REQUEST['limit']:250;
	if($f['limit'] < 25 || $f['limit'] > 5000){$f['limit']=250;}
	return $f;
}
//---------- begin function logsUserLogSearch ----
/**
* @describe searches the parsed entries newest-first. Trace lines (LDAP request / calling host /
*	fields-updated) are hidden unless type=trace or trace=1.
* @param userlog array - from logsUserLogLoad()
* @param f array - from logsUserLogFilters()
* @return array ['rows'=>array,'total'=>int,'shown'=>int,'limit'=>int]
*/
function logsUserLogSearch($userlog,$f){
	$rows=array();
	$total=0;
	$q=strtolower($f['q']);
	$user=strtolower($f['user']);
	$from=strlen($f['from'])?strtotime($f['from']):0;
	$to=strlen($f['to'])?strtotime($f['to'])+86400:0;
	$labels=array('passed'=>'Login','failed'=>'Failed','error'=>'Error','logout'=>'Logout','trace'=>'Trace');
	$classes=array('passed'=>'is-success','failed'=>'is-danger','error'=>'is-warning','logout'=>'is-info','trace'=>'');
	for($i=count($userlog['entries'])-1;$i>=0;$i--){
		$e=$userlog['entries'][$i];
		if(strlen($f['type'])){
			if($e['type']!=$f['type']){continue;}
		}
		elseif($e['type']=='trace' && !$f['trace']){continue;}
		if(strlen($user) && strtolower($e['user'])!==$user){continue;}
		if(strlen($f['method']) && $e['method']!==$f['method']){continue;}
		if($from && $e['ts'] < $from){continue;}
		if($to && $e['ts'] >= $to){continue;}
		if(strlen($q) && strpos(strtolower($e['msg'].' '.$e['user'].' '.$e['ip'].' '.$e['reason'].' '.$e['detail']),$q)===false){continue;}
		$total++;
		if(count($rows) < $f['limit']){
			$e['label']=$labels[$e['type']];
			$e['class']=$classes[$e['type']];
			$rows[]=$e;
		}
	}
	return array('rows'=>$rows,'total'=>$total,'shown'=>count($rows),'limit'=>$f['limit']);
}
//---------- begin function logsUserLogOptions ----
/**
* @describe option lists for the search form selects/datalist, with the current selection marked
* @param userlog array - from logsUserLogLoad()
* @param f array - from logsUserLogFilters()
* @return array ['types'=>[],'methods'=>[],'limits'=>[],'users'=>[]] each row value,label,selected
*/
function logsUserLogOptions($userlog,$f){
	$opts=array('types'=>array(),'methods'=>array(),'limits'=>array(),'users'=>array());
	$types=array(''=>'All events','passed'=>'Logins','failed'=>'Failed logins','error'=>'System errors','logout'=>'Logouts','trace'=>'Trace lines only');
	foreach($types as $v=>$l){$opts['types'][]=array('value'=>$v,'label'=>$l,'selected'=>$f['type']===(string)$v?'selected':'');}
	$methods=array();
	$users=array();
	foreach($userlog['entries'] as $e){
		if(strlen($e['method'])){$methods[$e['method']]=1;}
		if(strlen($e['user']) && $e['type']!='trace'){$users[strtolower($e['user'])]=$e['user'];}
	}
	ksort($methods);
	ksort($users);
	$opts['methods'][]=array('value'=>'','label'=>'All methods','selected'=>'');
	foreach(array_keys($methods) as $m){$opts['methods'][]=array('value'=>$m,'label'=>$m,'selected'=>$f['method']===$m?'selected':'');}
	foreach(array(100,250,500,1000,2500) as $n){$opts['limits'][]=array('value'=>$n,'label'=>"{$n} rows",'selected'=>$f['limit']==$n?'selected':'');}
	foreach($users as $u){$opts['users'][]=array('value'=>$u);}
	return $opts;
}
//---------- begin function logsUserLogRaw ----
/**
* @describe last N raw lines of user.log, with passwords redacted
* @param userlog array - from logsUserLogLoad()
* @param lines int
* @return string
*/
function logsUserLogRaw($userlog,$lines=1000){
	return logsUserLogRedact(tailFile($userlog['file'],$lines));
}
//==================== Cron log viewer (func=cronlog) ====================
//---------- begin function logsCronLogLoad ----
/**
* @describe parses the tail of cron_scheduler.log or cron_worker.log, attributes each line to the
*	domain (config name) it belongs to, and returns the lines + stats for one domain (default: the
*	domain we are on). Worker lines only name the domain on "started child pid X for {host}", so
*	the host is carried to the rest via the child pid and cronlog_id. Exact duplicate timestamped
*	lines are dropped - the worker/scheduler echo each message AND append it to the log, and the
*	crontab redirects that echo into the same file.
* @param name string - cron_scheduler or cron_worker
* @param host string - domain to show; blank = current $CONFIG['name']; 'all' = every domain
* @param cron_id string - optional cron _id to narrow to (ids are per-domain, so only used with a host)
* @param only string - 'issues' to keep only error/warning/failed/released lines
* @return array - name,file,exists,size_verbose,age,age_verbose,host,cron_id,only,hosts,stats,crons,lines,line_count,dupes
* @usage $cronlog=logsCronLogLoad('cron_worker','',$_REQUEST['cron_id']);
*/
function logsCronLogLoad($name,$host='',$cron_id='',$only=''){
	global $CONFIG;
	$name=in_array($name,array('cron_scheduler','cron_worker'))?$name:'cron_worker';
	if(!strlen($host)){$host=$CONFIG['name'];}
	$cron_id=isNum($cron_id)?(int)$cron_id:'';
	$out=array(
		'name'=>$name,'title'=>$name=='cron_worker'?'Cron Worker':'Cron Scheduler',
		'file'=>getWaSQLPath('logs')."/{$name}.log",'exists'=>false,
		'host'=>$host,'current_host'=>$CONFIG['name'],'cron_id'=>$cron_id,'only'=>$only=='issues'?'issues':'',
		'hosts'=>array(),'crons'=>array(),'lines'=>array(),'line_count'=>0,'dupes'=>0,
		'first'=>'','last'=>'',
		'is_worker'=>$name=='cron_worker',
		'other_name'=>$name=='cron_worker'?'cron_scheduler':'cron_worker',
		'other_title'=>$name=='cron_worker'?'Scheduler':'Worker'
	);
	if(!is_file($out['file'])){
		$out['hosts'][]=array('host'=>$CONFIG['name'],'count'=>0,'selected'=>$host==$CONFIG['name']?'selected':'');
		return $out;
	}
	$out['exists']=true;
	$out['size_verbose']=verboseSize(filesize($out['file']));
	$out['age']=time()-filemtime($out['file']);
	$out['age_verbose']=verboseTime($out['age']);
	$raw=tailFile($out['file'],20000);
	$rawlines=preg_split('/\r?\n/',(string)$raw);
	$entries=$name=='cron_worker'?logsCronLogParseWorker($rawlines,$out['dupes']):logsCronLogParseScheduler($rawlines,$out['dupes']);
	//hosts seen (for the domain picker) - include the current one even if it never shows up
	$hosts=array($CONFIG['name']=>0);
	foreach($entries as $e){
		if(strlen($e['host'])){
			if(!isset($hosts[$e['host']])){$hosts[$e['host']]=0;}
			$hosts[$e['host']]++;
		}
		if(strlen($e['time'])){
			if($out['first']===''){$out['first']=$e['time'];}
			$out['last']=$e['time'];
		}
	}
	ksort($hosts);
	foreach($hosts as $h=>$cnt){
		$out['hosts'][]=array('host'=>$h,'count'=>$cnt,'selected'=>$h==$host?'selected':'');
	}
	//filter to this domain (and cron)
	$filtered=array();
	foreach($entries as $e){
		if($host!='all' && $e['host']!==$host){continue;}
		if($cron_id!=='' && $host!='all' && (string)$e['cron_id']!==(string)$cron_id){continue;}
		$filtered[]=$e;
	}
	$out['stats']=$name=='cron_worker'?logsCronLogWorkerStats($filtered,$entries):logsCronLogSchedulerStats($filtered,$entries);
	$out['crons']=logsCronLogCrons($filtered,$name,$host=='all');
	//lines to display - newest first, capped
	$show=array();
	foreach($filtered as $e){
		if($out['only']=='issues' && !$e['issue']){continue;}
		$show[]=$e;
	}
	$out['line_count']=count($show);
	$out['lines']=array_slice(array_reverse($show),0,750);
	foreach($out['lines'] as $i=>$e){
		$out['lines'][$i]['line_class']=logsCronLogLineClass($e['kind']);
		$out['lines'][$i]['show_host']=$host=='all'?$e['host']:'';
	}
	//row views only see their own row, so give each what its filter link needs
	foreach($out['crons'] as $i=>$r){
		$out['crons'][$i]['log']=$name;
		$out['crons'][$i]['filter_host']=$host=='all'?$r['host']:$host;
		$out['crons'][$i]['show_domain']=$host=='all';
	}
	$out['is_worker']=$name=='cron_worker';
	$out['other_name']=$name=='cron_worker'?'cron_scheduler':'cron_worker';
	$out['other_title']=$name=='cron_worker'?'Scheduler':'Worker';
	$out['stale']=$out['age'] > 300;
	return $out;
}
//---------- begin function logsCronLogTime ----
/**
* @describe converts a log timestamp to unix time (0 if unparseable)
* @param str string - 'Y-m-d H:i:s' or 'Ymd H:i:s'
* @return int
*/
function logsCronLogTime($str){
	$str=trim($str);
	if(preg_match('/^\d{8} \d{2}:\d{2}:\d{2}$/',$str)){
		$d=DateTime::createFromFormat('Ymd H:i:s',$str);
		return $d?$d->getTimestamp():0;
	}
	$t=strtotime($str);
	return $t?$t:0;
}
//---------- begin function logsCronLogEntry ----
/**
* @describe builds one normalized log entry
* @return array
*/
function logsCronLogEntry($text,$ts=0,$host='',$cron_id='',$cron_name='',$kind='info'){
	return array(
		'text'=>$text,'ts'=>$ts,'time'=>$ts?date('Y-m-d H:i:s',$ts):'','host'=>(string)$host,
		'cron_id'=>$cron_id,'cron_name'=>$cron_name,'kind'=>$kind,'code'=>'','dur'=>'',
		'issue'=>in_array($kind,array('error','warning','failed','released'))
	);
}
//---------- begin function logsCronLogPhpKind ----
/**
* @describe classifies a raw PHP error line: error, warning, or '' if it is not one
* @param line string
* @return string
*/
function logsCronLogPhpKind($line){
	if(preg_match('/(PHP )?(Fatal error|Parse error|Uncaught|Exception)/i',$line)){return 'error';}
	if(preg_match('/(PHP )?(Warning|Notice|Deprecated)\s*:/i',$line)){return 'warning';}
	if(preg_match('/\berror\b/i',$line)){return 'error';}
	return '';
}
//---------- begin function logsCronLogTempHost ----
/**
* @describe pulls the domain out of a php/temp/{host}_php_*.php path in an error line
* @param line string
* @return string
*/
function logsCronLogTempHost($line){
	if(preg_match('/temp[\/\\\\]([a-z0-9\.\-]+)_php_[a-f0-9]+\.php/i',$line,$m)){return $m[1];}
	return '';
}
//---------- begin function logsCronLogParseScheduler ----
/**
* @describe parses cron_scheduler.log lines
* @param lines array - raw lines, oldest first
* @param dupes int - by reference, count of dropped duplicate lines
* @return array of entries
*/
function logsCronLogParseScheduler($lines,&$dupes){
	$entries=array();
	$seen=array();
	foreach($lines as $line){
		$line=rtrim($line);
		if(!strlen(trim($line))){continue;}
		if(preg_match('/^time:/',$line)){
			if(isset($seen[$line])){$dupes++;continue;}
			$seen[$line]=1;
		}
		if(preg_match('/^Host:([^,]+), Loop: (\d+), Ymdhis: (\d{8} [\d:]{8}), Count: (\d+)/',$line,$m)){
			$e=logsCronLogEntry($line,logsCronLogTime($m[3]),trim($m[1]),'','','loop');
			$e['code']=(int)$m[4];
			$entries[]=$e;
			continue;
		}
		if(preg_match('/^time:([\d\-]+ [\d:]+), db:([^,]+), cron_id:(\d+), cron_name:(.*?), msg:\s*(.*)$/',$line,$m)){
			$kind='msg';
			if(stringContains($m[5],'run_now')){$kind='run_now';}
			elseif(stringContains($m[5],'error') || stringContains($m[5],'fail')){$kind='error';}
			$entries[]=logsCronLogEntry($line,logsCronLogTime($m[1]),trim($m[2]),(int)$m[3],trim($m[4]),$kind);
			continue;
		}
		if(preg_match('/^time:([\d\-]+ [\d:]+), (.*)$/',$line,$m)){
			$host='';
			$kind='msg';
			if(preg_match('/^(\S+) - failed to connect/i',$m[2],$h)){$host=$h[1];$kind='error';}
			elseif(preg_match('/^db:([^,]+),/',$m[2],$h)){$host=trim($h[1]);}
			elseif(logsCronLogPhpKind($m[2])){$kind=logsCronLogPhpKind($m[2]);}
			$entries[]=logsCronLogEntry($line,logsCronLogTime($m[1]),$host,'','',$kind);
			continue;
		}
		//untimed: php errors or other stdout
		$kind=logsCronLogPhpKind($line);
		$entries[]=logsCronLogEntry($line,0,logsCronLogTempHost($line),'','',$kind?$kind:'output');
	}
	return $entries;
}
//---------- begin function logsCronLogParseWorker ----
/**
* @describe parses cron_worker.log lines, carrying the domain from "started child pid X for {host}"
*	to that child's other lines (by pid and cronlog_id). Untimed lines (PHP warnings, page output)
*	go to the domain in a php/temp/{host}_php_ path, else to the domain of the children running at
*	that moment when they all belong to one domain.
* @param lines array - raw lines, oldest first
* @param dupes int - by reference, count of dropped duplicate lines
* @return array of entries
*/
function logsCronLogParseWorker($lines,&$dupes){
	$entries=array();
	$seen=array();
	$pidhost=array();		//child pid => host
	$loghost=array();		//cron_id|cronlog_id => host
	$pending=array();		//cron_id => [entry index,...] parent lines waiting for their "started child" line
	$open=array();			//child pid => host, still running
	foreach($lines as $line){
		$line=rtrim($line);
		if(!strlen(trim($line))){continue;}
		if(preg_match('/^time:/',$line)){
			if(isset($seen[$line])){$dupes++;continue;}
			$seen[$line]=1;
		}
		if(preg_match('/^time:([\d\-]+ [\d:]+), Cron ID:(\d+) - (.*)$/',$line,$m)){
			$ts=logsCronLogTime($m[1]);
			$cid=(int)$m[2];
			$rest=$m[3];
			if(preg_match('/^started child pid (\d+) for (\S+)/',$rest,$s)){
				$host=$s[2];
				$pidhost[$s[1]]=$host;
				$open[$s[1]]=$host;
				//the parent's "Name:..., cronlog_id:" line came just before this one
				//oldest unclaimed parent line for this cron id from the same moment (stale ones are dropped)
				$idx=null;
				while(!empty($pending[$cid])){
					$try=array_shift($pending[$cid]);
					if($ts-$entries[$try]['ts'] <= 5){$idx=$try;break;}
				}
				if(!is_null($idx)){
					$entries[$idx]['host']=$host;
					$loghost["{$cid}|{$entries[$idx]['code']}"]=$host;
					$name=$entries[$idx]['cron_name'];
				}
				else{$name='';}
				$entries[]=logsCronLogEntry($line,$ts,$host,$cid,$name,'start');
				continue;
			}
			if(preg_match('/^Name:(.*?), cronlog_id:(\d+), crontype:[^,]*, cmd:.*, cron_pid:(\d+)$/',$rest,$s)){
				$key="{$cid}|{$s[2]}";
				$host=isset($pidhost[$s[3]])?$pidhost[$s[3]]:(isset($loghost[$key])?$loghost[$key]:'');
				$e=logsCronLogEntry($line,$ts,$host,$cid,trim($s[1]),'info');
				//stash the cronlog_id in 'code' until the started line claims it
				$e['code']=$s[2];
				$entries[]=$e;
				if(!strlen($host)){
					$pending[$cid][]=count($entries)-1;
				}
				continue;
			}
			if(preg_match('/^Name:(.*?), child pid (\d+) finished with exit code (-?\d+) in ([\d\.]+)s/',$rest,$s)){
				$host=isset($pidhost[$s[2]])?$pidhost[$s[2]]:'';
				unset($open[$s[2]]);
				$code=(int)$s[3];
				$e=logsCronLogEntry($line,$ts,$host,$cid,trim($s[1]),$code==0?'finish':'failed');
				$e['code']=$code;
				$e['dur']=(float)$s[4];
				$entries[]=$e;
				continue;
			}
			if(preg_match('/^Name:(.*?), child pid (\d+) exited with code (-?\d+) without finishing/',$rest,$s)){
				$host=isset($pidhost[$s[2]])?$pidhost[$s[2]]:'';
				$e=logsCronLogEntry($line,$ts,$host,$cid,trim($s[1]),'released');
				$e['code']=(int)$s[3];
				$entries[]=$e;
				continue;
			}
			if(preg_match('/^Name:(.*?), process_pid: (\d+) finished/',$rest,$s)){
				$host=isset($pidhost[$s[2]])?$pidhost[$s[2]]:'';
				$entries[]=logsCronLogEntry($line,$ts,$host,$cid,trim($s[1]),'done');
				continue;
			}
			$name=preg_match('/^Name:([^,]+)/',$rest,$s)?trim($s[1]):'';
			$kind=(stringContains($rest,'failed') || stringContains($rest,'error'))?'error':'info';
			$host='';
			if(preg_match_all('/\b(\d{3,})\b/',$rest,$p)){
				foreach($p[1] as $pid){if(isset($pidhost[$pid])){$host=$pidhost[$pid];break;}}
			}
			$entries[]=logsCronLogEntry($line,$ts,$host,$cid,$name,$kind);
			continue;
		}
		//untimed: php errors or page output from a child
		$kind=logsCronLogPhpKind($line);
		$host=logsCronLogTempHost($line);
		if(!strlen($host)){
			$openhosts=array_unique(array_values($open));
			if(count($openhosts)==1){$host=array_shift($openhosts);}
		}
		$ts=0;
		if(preg_match('/^time:([\d\-]+ [\d:]+),/',$line,$m)){$ts=logsCronLogTime($m[1]);}
		$entries[]=logsCronLogEntry($line,$ts,$host,'','',$kind?$kind:'output');
	}
	//cronlog_id was only parked in 'code' for matching
	foreach($entries as $i=>$e){
		if($e['kind']=='info'){$entries[$i]['code']='';}
	}
	return $entries;
}
//---------- begin function logsCronLogWorkerStats ----
/**
* @describe tile numbers for the worker log
* @param entries array - this domain's entries
* @param all array - every entry (for log-wide freshness and unattributed problems)
* @return array
*/
function logsCronLogWorkerStats($entries,$all){
	$now=time();
	$s=array('jobs'=>0,'jobs_hour'=>0,'failed'=>0,'released'=>0,'errors'=>0,'warnings'=>0,
		'avg'=>0,'max'=>0,'max_name'=>'','last'=>'','last_age'=>'','unattributed'=>0,'crons'=>0);
	$durs=array();
	$crons=array();
	foreach($entries as $e){
		if($e['ts']){$s['last']=$e['time'];$lastts=$e['ts'];}
		if(strlen($e['cron_name'])){$crons[$e['cron_id'].'|'.$e['cron_name']]=1;}
		switch($e['kind']){
			case 'finish':
			case 'failed':
				$s['jobs']++;
				if($e['ts'] && $now-$e['ts']<=3600){$s['jobs_hour']++;}
				if($e['kind']=='failed'){$s['failed']++;}
				$durs[]=$e['dur'];
				if($e['dur']>$s['max']){$s['max']=$e['dur'];$s['max_name']=$e['cron_name'];}
			break;
			case 'released':$s['released']++;break;
			case 'error':$s['errors']++;break;
			case 'warning':$s['warnings']++;break;
		}
	}
	$s['crons']=count($crons);
	$s['avg']=count($durs)?round(array_sum($durs)/count($durs),2):0;
	if(isset($lastts)){$s['last_age']=verboseTime($now-$lastts);}
	$s['last_age_secs']=isset($lastts)?$now-$lastts:-1;
	foreach($all as $e){
		if(!strlen($e['host']) && $e['issue']){$s['unattributed']++;}
	}
	return $s;
}
//---------- begin function logsCronLogSchedulerStats ----
/**
* @describe tile numbers for the scheduler log
* @param entries array - this domain's entries
* @param all array - every entry (for unattributed problems)
* @return array
*/
function logsCronLogSchedulerStats($entries,$all){
	$now=time();
	$s=array('triggers'=>0,'triggers_hour'=>0,'loops'=>0,'loops_busy'=>0,'errors'=>0,'warnings'=>0,
		'crons'=>0,'last'=>'','last_age'=>'','unattributed'=>0);
	$crons=array();
	foreach($entries as $e){
		if($e['ts']){$s['last']=$e['time'];$lastts=$e['ts'];}
		switch($e['kind']){
			case 'run_now':
				$s['triggers']++;
				if($e['ts'] && $now-$e['ts']<=3600){$s['triggers_hour']++;}
				$crons[$e['cron_id'].'|'.$e['cron_name']]=1;
			break;
			case 'loop':
				$s['loops']++;
				if($e['code']>0){$s['loops_busy']++;}
			break;
			case 'error':$s['errors']++;break;
			case 'warning':$s['warnings']++;break;
		}
	}
	$s['crons']=count($crons);
	if(isset($lastts)){$s['last_age']=verboseTime($now-$lastts);}
	$s['last_age_secs']=isset($lastts)?$now-$lastts:-1;
	foreach($all as $e){
		if(!strlen($e['host']) && $e['issue']){$s['unattributed']++;}
	}
	return $s;
}
//---------- begin function logsCronLogCrons ----
/**
* @describe per-cron breakdown rows for the cron log viewer
* @param entries array - the domain's entries
* @param name string - cron_scheduler or cron_worker
* @param showhost boolean - key rows by host too (the "all domains" view)
* @return array
*/
function logsCronLogCrons($entries,$name,$showhost=false){
	$rows=array();
	foreach($entries as $e){
		if(!strlen($e['cron_name']) && $e['cron_id']===''){continue;}
		$key=($showhost?$e['host'].'|':'').$e['cron_id'].'|'.$e['cron_name'];
		if(!isset($rows[$key])){
			$rows[$key]=array('host'=>$e['host'],'cron_id'=>$e['cron_id'],'cron_name'=>$e['cron_name'],
				'runs'=>0,'failed'=>0,'released'=>0,'durs'=>array(),'max'=>0,'last'=>'','lastts'=>0,'gaps'=>array());
		}
		$r=&$rows[$key];
		if(!strlen($r['cron_name']) && strlen($e['cron_name'])){$r['cron_name']=$e['cron_name'];}
		$counts=$name=='cron_worker'?in_array($e['kind'],array('finish','failed')):$e['kind']=='run_now';
		if($counts){
			$r['runs']++;
			if($r['lastts'] && $e['ts']){$r['gaps'][]=$e['ts']-$r['lastts'];}
			if($e['ts']){$r['lastts']=$e['ts'];$r['last']=$e['time'];}
			if($e['kind']=='failed'){$r['failed']++;}
			if(strlen($e['dur'])){$r['durs'][]=$e['dur'];if($e['dur']>$r['max']){$r['max']=$e['dur'];}}
		}
		if($e['kind']=='released'){$r['released']++;}
		unset($r);
	}
	$out=array();
	foreach($rows as $r){
		if(!$r['runs'] && !$r['released']){continue;}
		$r['avg']=count($r['durs'])?round(array_sum($r['durs'])/count($r['durs']),2):'';
		$r['every']=count($r['gaps'])?verboseTime((int)round(array_sum($r['gaps'])/count($r['gaps']))):'';
		$r['row_class']=($r['failed'] || $r['released'])?'is-danger':'';
		unset($r['durs'],$r['gaps']);
		$out[]=$r;
	}
	usort($out,function($a,$b){
		$c=strcmp($a['host'],$b['host']);
		if($c){return $c;}
		return (int)$a['cron_id']-(int)$b['cron_id'];
	});
	return $out;
}
//---------- begin function logsCronLogLineClass ----
/**
* @describe css class for a displayed log line
* @param kind string
* @return string
*/
function logsCronLogLineClass($kind){
	switch($kind){
		case 'error':case 'failed':return 'clog-line is-error';
		case 'warning':case 'released':return 'clog-line is-warning';
		case 'start':case 'run_now':return 'clog-line is-start';
		case 'loop':case 'output':return 'clog-line is-muted';
	}
	return 'clog-line';
}
?>