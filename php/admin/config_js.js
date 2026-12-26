function configAuthMethodChanged(){
	let el=document.querySelector('#config_auth_method');
	let auth=el.options[el.selectedIndex].value;
	el.dataset.func='config_users_'+auth;
	el.dataset._menu='config';
	el.dataset.nav='/php/admin.php';
	wacss.nav(el);
	return true;
}
function configLogsViewFile(file){
	let params={setprocessing:0,'_menu':'config',func:'config_logs_view_file',file:file};
	return wacss.ajaxGet('/php/admin.php','centerpop',params);
}
