<?php
/*
	XLSX writer - dependency-free multi-sheet Excel writer (an .xlsx is a zip of a few XML parts).
	Requires only the ZipArchive PHP extension.
	See also xlsx-reader.php (reader) and phpexcel.php (phpexcelArrays2xlsx one-sheet wrapper).
*/

//---------- begin function xlsxColName--------------------------------------
/**
* @describe Excel column letters for a 1-based column number (1 = A, 27 = AA)
* @param n int 1-based column number
* @return string
* @usage $letters=xlsxColName(27); // AA
*/
function xlsxColName($n){
	$s='';
	while($n>0){$m=($n-1)%26;$s=chr(65+$m).$s;$n=intdiv($n-1,26);}
	return $s;
}
//---------- begin function xlsxXmlEsc--------------------------------------
/**
* @describe escapes text for XML and strips the control characters Excel refuses
* @param s string
* @return string
*/
function xlsxXmlEsc($s){
	$s=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/','',(string)$s);
	return htmlspecialchars($s,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}
//---------- begin function xlsxSheetName--------------------------------------
/**
* @describe makes a legal, unique worksheet name (max 31 chars, none of []:*?/\)
* @param name string desired name
* @param used array names already taken (lowercased keys), passed by reference
* @return string
*/
function xlsxSheetName($name,&$used){
	$name=trim(preg_replace('/[\[\]\:\*\?\/\\\\]/','-',(string)$name));
	$name=trim($name,"'");
	if($name===''){$name='Sheet';}
	$name=mb_substr($name,0,31,'UTF-8');
	$base=$name;$k=2;
	while(isset($used[strtolower($name)])){$name=mb_substr($base,0,28,'UTF-8').' '.$k;$k++;}
	$used[strtolower($name)]=1;
	return $name;
}
//---------- begin function xlsxSheetXml--------------------------------------
/**
* @describe builds one worksheet as XML
* @param headers array column header labels
* @param types array type per column: s=text, n=number, money|m=money (#,##0.00), date|d=date (yyyy-mm-dd)
* @param rows array list of row arrays (values in header order)
* @param params array [-freeze_header] bool default true, [-autofilter] bool default true, [widths] array of fixed widths
* @return string
*/
function xlsxSheetXml($headers,$types,$rows,$params=array()){
	$decl='<'.'?xml version="1.0" encoding="UTF-8" standalone="yes"?'.'>';
	$ncols=count($headers);
	$w=array();
	foreach($headers as $i=>$h){$w[$i]=max(8,mb_strlen((string)$h,'UTF-8')+3);}
	$sd='<row r="1">';
	foreach($headers as $i=>$h){
		$sd.='<c r="'.xlsxColName($i+1).'1" t="inlineStr" s="1"><is><t xml:space="preserve">'.xlsxXmlEsc($h).'</t></is></c>';
	}
	$sd.='</row>';
	$rn=1;
	foreach($rows as $r){
		$rn++;
		$sd.='<row r="'.$rn.'">';
		for($i=0;$i<$ncols;$i++){
			$v=isset($r[$i])?$r[$i]:'';
			if($v===''||$v===null){continue;}
			if(is_bool($v)){$v=$v?1:0;}
			$t=isset($types[$i])?strtolower((string)$types[$i]):'s';
			$ref=xlsxColName($i+1).$rn;
			if(($t=='m'||$t=='money') && is_numeric($v)){
				$sd.='<c r="'.$ref.'" s="2"><v>'.number_format((float)$v,2,'.','').'</v></c>';
				$w[$i]=max($w[$i],12);
			}elseif(($t=='n'||$t=='number') && is_numeric($v)){
				$sd.='<c r="'.$ref.'"><v>'.(0+$v).'</v></c>';
				$w[$i]=max($w[$i],strlen((string)$v)+2);
			}elseif(($t=='d'||$t=='date') && preg_match('/^\d{4}-\d{2}-\d{2}/',(string)$v) && substr((string)$v,0,4)!='0000'){
				$sd.='<c r="'.$ref.'" s="3"><v>'.(intdiv(strtotime(substr((string)$v,0,10).' 00:00:00 UTC'),86400)+25569).'</v></c>';
				$w[$i]=max($w[$i],12);
			}else{
				$sd.='<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.xlsxXmlEsc($v).'</t></is></c>';
				$longest=0;
				foreach(preg_split('/\r\n|\r|\n/',(string)$v) as $line){$longest=max($longest,mb_strlen($line,'UTF-8'));}
				$w[$i]=max($w[$i],$longest+2);
			}
		}
		$sd.='</row>';
	}
	$colsXml='<cols>';
	foreach($w as $i=>$width){
		if(isset($params['widths'][$i]) && is_numeric($params['widths'][$i])){$width=$params['widths'][$i];}
		$colsXml.='<col min="'.($i+1).'" max="'.($i+1).'" width="'.min(60,$width).'" customWidth="1"/>';
	}
	$colsXml.='</cols>';
	$freeze=!isset($params['-freeze_header']) || $params['-freeze_header'];
	$filter=(!isset($params['-autofilter']) || $params['-autofilter']) && count($rows) && $ncols;
	$last=xlsxColName(max(1,$ncols)).($rn);
	$view='<sheetViews><sheetView workbookViewId="0">'.($freeze?'<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>':'').'</sheetView></sheetViews>';
	return $decl.'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$view
		.($ncols?$colsXml:'').'<sheetData>'.$sd.'</sheetData>'.($filter?'<autoFilter ref="A1:'.$last.'"/>':'').'</worksheet>';
}
//---------- begin function xlsxWriteBook--------------------------------------
/**
* @describe writes a multi-sheet .xlsx workbook with no external library (inline strings, real dates and money formats, bold frozen header row, auto column widths capped at 60)
* @param sheets array  ["Sheet name"=>["recs"=>[[...],...], "cols"=>[...], "widths"=>[...]], ...]
*	recs   - list of rows; each row is an assoc array (headers come from the first row's keys) or a plain list (then give "headers")
*	headers- optional list of header labels (required when recs rows are plain lists)
*	cols   - optional column types, by position (list) or by header name (assoc): s=text (default), n=number, money, date
*	widths - optional fixed column widths by position; default is auto
* @param params array
*	[-file] string  save to this path and return true (or an error string)
*	[-download] boolean  send download headers, stream the file and exit
*	[-name] string  download filename - defaults to file.xlsx
*	[-header_color] string  header row background, hex like #d7d7e1 - defaults to #d7e6ea
*	[-freeze_header] boolean  freeze the header row - defaults to true
*	[-autofilter] boolean  add header filter buttons - defaults to true
*	with neither -file nor -download the binary xlsx is returned
* @return mixed binary string, true, or an error string
* @usage $bin=xlsxWriteBook(['People'=>['recs'=>$recs,'cols'=>['created'=>'date','balance'=>'money']]]);
*/
function xlsxWriteBook($sheets,$params=array()){
	if(!class_exists('ZipArchive')){return 'xlsxWriteBook error: the PHP ZipArchive extension is required';}
	if(!is_array($sheets) || !count($sheets)){return 'xlsxWriteBook error: no sheets';}
	$color=isset($params['-header_color'])?preg_replace('/[^0-9A-Fa-f]/','',$params['-header_color']):'d7e6ea';
	if(strlen($color)==8){$color=substr($color,2);}
	if(strlen($color)!=6 && $color!==''){$color='d7e6ea';}
	$decl='<'.'?xml version="1.0" encoding="UTF-8" standalone="yes"?'.'>';
	$tmp=tempnam(sys_get_temp_dir(),'xlsx');
	$zip=new ZipArchive();
	if($zip->open($tmp,ZipArchive::OVERWRITE|ZipArchive::CREATE)!==true){return 'xlsxWriteBook error: unable to create zip';}
	$ct=$decl.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
	$wb=$decl.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
	$rels=$decl.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
	$used=array();
	$n=0;
	foreach($sheets as $sname=>$sheet){
		$n++;
		$recs=isset($sheet['recs']) && is_array($sheet['recs'])?array_values($sheet['recs']):array();
		$headers=isset($sheet['headers']) && is_array($sheet['headers'])?array_values($sheet['headers']):array();
		if(!count($headers) && count($recs) && is_array($recs[0])){$headers=array_keys($recs[0]);}
		$types=array();
		if(isset($sheet['cols']) && is_array($sheet['cols'])){
			foreach($headers as $i=>$h){
				if(isset($sheet['cols'][$h])){$types[$i]=$sheet['cols'][$h];}
				elseif(isset($sheet['cols'][$i])){$types[$i]=$sheet['cols'][$i];}
			}
		}
		$rows=array();
		foreach($recs as $r){
			if(!is_array($r)){$r=array($r);}
			$assoc=array_keys($r)!==range(0,count($r)-1);
			if($assoc && count($headers) && !isset($sheet['headers'])){
				$row=array();
				foreach($headers as $h){$row[]=isset($r[$h])?$r[$h]:'';}
				$rows[]=$row;
			}else{
				$rows[]=array_values($r);
			}
		}
		$sp=$params;
		if(isset($sheet['widths'])){$sp['widths']=$sheet['widths'];}
		$zip->addFromString('xl/worksheets/sheet'.$n.'.xml',xlsxSheetXml($headers,$types,$rows,$sp));
		$ct.='<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
		$wb.='<sheet name="'.xlsxXmlEsc(xlsxSheetName($sname,$used)).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
		$rels.='<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
	}
	$rels.='<Relationship Id="rId'.($n+1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
	$ct.='</Types>';
	$wb.='</sheets></workbook>';
	$fill=$color!==''?'<fill><patternFill patternType="solid"><fgColor rgb="FF'.strtoupper($color).'"/><bgColor indexed="64"/></patternFill></fill>':'<fill><patternFill patternType="none"/></fill>';
	$styles=$decl.'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy\-mm\-dd"/></numFmts>'
		.'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
		.'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'.$fill.'</fills>'
		.'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
		.'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
		.'<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
		.'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
	$zip->addFromString('[Content_Types].xml',$ct);
	$zip->addFromString('_rels/.rels',$decl.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
	$zip->addFromString('xl/workbook.xml',$wb);
	$zip->addFromString('xl/_rels/workbook.xml.rels',$rels);
	$zip->addFromString('xl/styles.xml',$styles);
	if(!$zip->close()){@unlink($tmp);return 'xlsxWriteBook error: unable to finish zip';}
	if(!empty($params['-file'])){
		$ok=@copy($tmp,$params['-file']);
		@unlink($tmp);
		return $ok?true:'xlsxWriteBook error: unable to write '.$params['-file'];
	}
	$bin=file_get_contents($tmp);
	@unlink($tmp);
	if(!empty($params['-download'])){
		$name=isset($params['-name'])?$params['-name']:'file.xlsx';
		header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
		header('Content-Disposition: attachment; filename="'.str_replace(array('"',"\r","\n"),'',$name).'"');
		header('Content-Length: '.strlen($bin));
		header('Cache-Control: max-age=0');
		echo $bin;
		exit;
	}
	return $bin;
}
