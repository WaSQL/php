<?php
	/*
	 * the current database is the master. Get the slave - the database to sync with
	 * */
	global $CONFIG;
	global $ALLCONFIG;
	//sync_target - refresh from config until authenticated so a changed target takes effect
	if(!isset($_SESSION['sync_target']) || !isset($_SESSION['sync_target_auth'])){
		$_SESSION['sync_target']=syncronizeGetTarget();
	}
	//sync_target_url - rebuild if it was built for a different target or the target is not a known host
	if(isset($_SESSION['sync_target_url']) && (!isset($_SESSION['sync_target_url_for']) || $_SESSION['sync_target_url_for'] != $_SESSION['sync_target'])){
		unset($_SESSION['sync_target_url']);
	}
	if(!isset($ALLCONFIG[$_SESSION['sync_target']]['name'])){
		unset($_SESSION['sync_target_url']);
	}
	elseif(!isset($_SESSION['sync_target_url']) || !strlen($_SESSION['sync_target_url'])){
		$target=$_SESSION['sync_target'];
		$_SESSION['sync_target_url_for']=$target;
		$uhost=getUniqueHost($ALLCONFIG[$target]['name']);
		$base=$ALLCONFIG[$target]['name'];
		if($uhost==$ALLCONFIG[$target]['name'] && stringContains($uhost,'.')){$base="www.{$base}";}
		if(isset($ALLCONFIG[$target]['admin_url']) && strlen($ALLCONFIG[$target]['admin_url'])){
			$_SESSION['sync_target_url']=$ALLCONFIG[$target]['admin_url'];
		}
		elseif(isset($ALLCONFIG[$target]['admin_insecure']) && $ALLCONFIG[$target]['admin_insecure']==1){
			$_SESSION['sync_target_url']="http://{$base}/php/admin.php";
		}
		else{
			$_SESSION['sync_target_url']="https://{$base}/php/admin.php";
		}
	}
	//echo printValue($_SESSION);exit;
	if(!isset($_SESSION['sync_target'])){
		$_SESSION['sync_target']=syncronizeGetTarget();
	}
	if(!strlen($_SESSION['sync_target'])){
		//not setup for syncronize
		$error="Not setup for syncronize. No target specified.";
		setView('error',1);
		return;
	}
	if(!isset($ALLCONFIG[$_SESSION['sync_target']]['name'])){
		//target is not a host name in config.xml (e.g. a database name), so no target URL can be built
		$error="Sync target '".encodeHtml($_SESSION['sync_target'])."' is not a host name in config.xml. Choose a Target Host on the Config page.";
		setView('error',1);
		return;
	}
	if(isset($_REQUEST['sync_target_user']) && isset($_REQUEST['sync_target_pass'])){
		 $user=addslashes($_REQUEST['sync_target_user']);
		 $pass=addslashes($_REQUEST['sync_target_pass']);
		 //echo printValue(array($user,$pass));exit;
		 //echo "HH";exit;
		 $json=synchronizeGetAuth($user,$pass);
		 if(isset($json['auth']) && strlen($json['auth'])){
			$_SESSION['sync_target_auth']=$json['auth'];
		}
		else{
			$synctables=adminGetSynchronizeTables();
			$_SESSION['sync_target']=syncronizeGetTarget();
			unset($_SESSION['sync_target_auth']);
			unset($json['body']);
			setView('sync_auth',1);
			return;
		}
	}
	if(!isset($_SESSION['sync_target_auth'])){
		//check the log table once
		checkDBTableSchema('_synchronize');
		$synctables=adminGetSynchronizeTables();
		$_SESSION['sync_target']=syncronizeGetTarget();
		unset($_SESSION['sync_target_auth']);
		setView('sync_auth',1);
		return;
	}
	global $setactive;
	switch(strtolower($_REQUEST['func'])){
		case 'unauth':
			$_SESSION['sync_target']=syncronizeGetTarget();
			unset($_SESSION['sync_target_auth']);
			$synctables=adminGetSynchronizeTables();
			setView('sync_auth',1);
			return;
		break;
		case 'table':
			$table=addslashes($_REQUEST['table']);
			setView('switch',1);
			return;
		break;
		case 'diff_details':
			$field=addslashes($_REQUEST['field']);
			setView('switch_field',1);
			return;
		break;
		case 'diff':
			$diffs=array();
			$id=addslashes($_REQUEST['id']);
			$table=addslashes($_REQUEST['table']);
			$marker=addslashes($_REQUEST['marker']);
			//push to target
			if($table=='schema'){
				$title="{$marker} - {$id}";
				$target_fields=synchronizeGetTargetSchema($id);
				$source_fields=array();
				$fields=getDBFieldInfo($id);
				foreach($fields as $field=>$info){
					if(isWasqlField($field)){continue;}
					$source_fields[]="{$field} {$info['_dbtype_ex']}";
				}
				$diff = diffText($source_fields,$target_fields, $id,'',300);
				if(!strlen($diff) || preg_match('/No differences found/i',$diff)){
					$diff=array(
						'source'=>$source_fields,
						'target'=>$target_fields
					);
					setView('sync_diffs_none',1);
					return;
				}
				$diffs[$id]=$diff;
				setView('sync_diffs',1);
				return;
			}
			if($table=='indexes'){
				$title="{$marker} - {$id}";
				$target_info=synchronizeGetTargetIndexes($id);
				$source_info=adminGetTableIndexInfo($id);
				$target_fields=adminGetTableIndexDefs($id,$target_info);
				$source_fields=adminGetTableIndexDefs($id,$source_info);
				$diff = diffText($source_fields,$target_fields, $id,'',300);
				if(!strlen($diff) || preg_match('/No differences found/i',$diff)){
					$diff=array(
						'source'=>$source_fields,
						'target'=>$target_fields
					);
					setView('sync_diffs_none',1);
					return;
				}
				$diffs[$id]=$diff;
				setView('sync_diffs',1);
				return;
			}
			$fields=adminGetSynchronizeFields($table);
			$target_rec=synchronizeGetTargetRecord($table,$id,$fields);
			if(isset($target_rec['error'])){
				$error=$target_rec['error'];
				setView('error',1);
				return;
			}
			//get local record
			$source_rec=getDBRecord(array('-table'=>$table,'_id'=>$id,'-fields'=>$fields));
			//compare them

			foreach($source_rec as $field=>$val){
				if(isWasqlField($field) || preg_match('/\_utime$/i',$field)){continue;}
				$arr_source=preg_split('/[\r\n]+/', trim($val));
				$arr_target=preg_split('/[\r\n]+/', trim($target_rec[$field]));
				$diff = diffText($arr_source,$arr_target, $field,'',300);
				if(!strlen($diff)){continue;}
				if(preg_match('/No differences found/i',$diff)){continue;}
				$diffs[$field]=$diff;
			}
			$title="{$table} - {$marker}";
			if(!count($diffs)){
				setView('sync_diffs_none',1);
				return;
			}
			//echo printValue($diffs);exit;
			//echo $diffs['controller'];exit;
			setView('sync_diffs',1);
			return;
		break;
		case 'revert':
			if(!isset($_REQUEST['id'])){
				$error="None selected";
				setView('error',1);
				return;
			}
			if(!is_array($_REQUEST['id'])){
				$_REQUEST['id']=array($_REQUEST['id']);
			}
			$ids=$_REQUEST['id'];
			$table=addslashes($_REQUEST['table']);
			setView('revert_verify',1);
			return;
		break;
		case 'revert_verified':
			if(!isset($_REQUEST['id']) || !isset($_REQUEST['table'])){
				$error="Missing params".printValue($_REQUEST);
				setView('error',1);
				return;
			}
			if(!is_array($_REQUEST['id'])){
				$_REQUEST['id']=array($_REQUEST['id']);
			}
			$ids=$_REQUEST['id'];
			$table=addslashes($_REQUEST['table']);
			$errors=array();
			//push to target
			if($table=='schema'){
				$schemas=array();
				$results=array("Reverting {$table} records");
				foreach($ids as $id){
					$fields=synchronizeGetTargetSchema($id);
					$new=isDBTable($id)?0:1;
					$ok=updateDBSchema($id,$fields,$new);
					$results[]="Table {$id} schema reverted";
				}
			}
			elseif($table=='indexes'){
				$results=array("Reverting {$table} records");
				foreach($ids as $id){
					$target_info=synchronizeGetTargetIndexes($id);
					$r=synchronizeApplyTableIndexes($id,$target_info);
					$results=array_merge($results,$r);
					$results[]="Table {$id} indexes reverted";
				}
			}
			else{
				$results=array("Reverting {$table} records");
				$fields=adminGetSynchronizeFields($table);
				foreach($ids as $id){
					$target_rec=synchronizeGetTargetRecord($table,$id,$fields);
					$target_rec['-table']=$table;
					$target_rec['-where']="_id={$id}";
					$r=editDBRecord($target_rec);
					if(is_array($r) || (is_string($r) && strlen($r) && !isNum($r))){
						$errors[]="Record {$id}: ".synchronizeErrorText($r);
						$results[]="Record {$id} FAILED";
					}
					else{$results[]=$r;}
				}
			}
			$notes="reverted local changes";
			//add log record
			$x=addDBRecord(array(
				'-table'	=> '_synchronize',
				'tablename'	=> $table,
				'ids'		=> json_encode($ids),
				'target'	=> 'none',
				'notes'		=> $notes,
				'results'	=> json_encode($results)
			));
			if(count($errors)){
				$error=implode('<br>',$errors);
				setView('error',1);
				return;
			}
			$_SESSION['sync_flash']=implode('<br>',(array)$results);
			setView('sync_verified',1);
			return;
		break;
		case 'sync':
			if(!isset($_REQUEST['id'])){
				$error="None selected";
				setView('error',1);
				return;
			}
			if(!is_array($_REQUEST['id'])){
				$_REQUEST['id']=array($_REQUEST['id']);
			}
			$ids=$_REQUEST['id'];
			$table=addslashes($_REQUEST['table']);
			setView('sync_verify',1);
			return;
		break;
		case 'sync_verified':
			if(!isset($_REQUEST['id']) || !isset($_REQUEST['table']) || !isset($_REQUEST['notes'])){
				$error="Missing params".printValue($_REQUEST);
				setView('error',1);
				return;
			}
			if(!is_array($_REQUEST['id'])){
				$_REQUEST['id']=array($_REQUEST['id']);
			}
			$ids=$_REQUEST['id'];
			$table=addslashes($_REQUEST['table']);
			$_SESSION['sync_notes']=$_REQUEST['notes'];
			$notes=addslashes($_REQUEST['notes']);
			//push to target
			if($table=='schema'){
				$schemas=array();
				foreach($ids as $id){
					$fields=getDBFieldInfo($id);
					foreach($fields as $field=>$info){
						if(isWasqlField($field)){continue;}
						$schemas[$id][]="{$field} {$info['_dbtype_ex']}";
					}
				}
				$results=synchronizeUpdateTargetSchemas($schemas);
			}
			elseif($table=='indexes'){
				$indexes=array();
				foreach($ids as $id){
					$indexes[$id]=adminGetTableIndexInfo($id);
				}
				$results=synchronizeUpdateTargetIndexes($indexes);
			}
			else{
				$idstr=implode(',',$ids);
				$recs=getDBRecords(array('-table'=>$table,'-where'=>"_id in ({$idstr})",'-index'=>'_id'));
				$results=synchronizeUpdateTargetRecords($table,$recs);
			}
			//echo $results;exit;
			//add log record
			$x=addDBRecord(array(
				'-table'	=> '_synchronize',
				'tablename'	=> $table,
				'ids'		=> json_encode($ids),
				'target'	=> $_SESSION['sync_target'],
				'notes'		=> $notes,
				'results'	=> json_encode($results)
			));
			$_SESSION['sync_flash']=implode('<br>',(array)$results);
			setView('sync_verified',1);
			return;
		break;
		case 'edit':
			$table=addslashes($_REQUEST['table']);
			$id=addslashes($_REQUEST['id']);
			setView('edit_record');
			return;
		break;
		default:
			global $target;
			global $setactive;
			$synctables=adminGetSynchronizeTables();

			$changes=synchronizeGetChanges($synctables);
			//echo printValue($changes);exit;
			if(isset($changes['error'])){
				$error=$changes['error'];
				setView('error',1);
				return;
			}
			//reselect the tab that was just synchronized (set by the sync_verified view's redirect)
			if(isset($_REQUEST['tab']) && isset($changes[$_REQUEST['tab']])){$setactive=$_REQUEST['tab'];}
			$flash=isset($_SESSION['sync_flash'])?$_SESSION['sync_flash']:'';
			unset($_SESSION['sync_flash']);
			setView('default',1);
		break;
	}
?>
