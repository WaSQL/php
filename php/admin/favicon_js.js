/*
	Favicon Generator (admin _menu=favicon) - client side.
	Renders every icon size from the master image on <canvas> (so SVG masters work without
	Imagick on the server), drives the live previews, and on submit packs the PNGs into the
	form's hidden fields for faviconGenerate() on the server.
*/
var faviconState={img:null,isSvg:false,svgText:'',w:0,h:0};

/**
 * @describe read a numeric/colour/checkbox setting from the generator form.
 * @param name string - input name
 * @return mixed
 */
function faviconOpt(name){
	let frm=document.getElementById('favicon_form');
	let el=frm.elements[name];
	if(!el){return null;}
	if(el.type=='checkbox'){return el.checked;}
	if(el.type=='range'){return parseFloat(el.value)||0;}
	return el.value;
}

/**
 * @describe draw the master image into a size x size canvas with background, margin and rounding.
 * @param size int - output pixels
 * @param bg string|null - fill colour, or null for transparent
 * @param margin number - percent of size left empty on each side
 * @param radius number - corner radius as percent of size (0-50)
 * @return HTMLCanvasElement
 */
function faviconRender(size,bg,margin,radius){
	let c=document.createElement('canvas');
	c.width=size;c.height=size;
	let ctx=c.getContext('2d');
	if(!faviconState.img){return c;}
	if(radius>0){
		let r=size*Math.min(radius,50)/100;
		ctx.beginPath();
		ctx.moveTo(r,0);
		ctx.arcTo(size,0,size,size,r);
		ctx.arcTo(size,size,0,size,r);
		ctx.arcTo(0,size,0,0,r);
		ctx.arcTo(0,0,size,0,r);
		ctx.closePath();
		ctx.clip();
	}
	if(bg){
		ctx.fillStyle=bg;
		ctx.fillRect(0,0,size,size);
	}
	let inner=size*(1-2*margin/100);
	let scale=Math.min(inner/faviconState.w,inner/faviconState.h);
	let dw=Math.max(1,Math.round(faviconState.w*scale));
	let dh=Math.max(1,Math.round(faviconState.h*scale));
	let src=faviconState.isSvg?faviconState.img:faviconStepDown(faviconState.img,faviconState.w,faviconState.h,dw,dh);
	ctx.imageSmoothingEnabled=true;
	ctx.imageSmoothingQuality='high';
	ctx.drawImage(src,(size-dw)/2,(size-dh)/2,dw,dh);
	return c;
}

/**
 * @describe halve a raster image repeatedly until it is close to the target size; a single big
 *   downscale in canvas aliases badly (jagged 16px icons).
 * @return CanvasImageSource
 */
function faviconStepDown(img,w,h,dw,dh){
	let src=img,sw=w,sh=h;
	while(sw/2 >= dw && sh/2 >= dh){
		let t=document.createElement('canvas');
		t.width=Math.round(sw/2);t.height=Math.round(sh/2);
		let tctx=t.getContext('2d');
		tctx.imageSmoothingEnabled=true;
		tctx.imageSmoothingQuality='high';
		tctx.drawImage(src,0,0,t.width,t.height);
		src=t;sw=t.width;sh=t.height;
	}
	return src;
}

/**
 * @describe render one output kind at a size using the current settings.
 * @param kind string - tab|apple|manifest
 * @param size int
 * @return HTMLCanvasElement
 */
function faviconKind(kind,size){
	switch(kind){
		case 'apple':
			return faviconRender(size,faviconOpt('apple_bg'),faviconOpt('apple_margin'),0);
		case 'manifest':
			return faviconRender(size,faviconOpt('manifest_bg'),faviconOpt('manifest_margin'),0);
		default:
			let bg=faviconOpt('tab_bgmode')=='color'?faviconOpt('tab_bg'):null;
			return faviconRender(size,bg,faviconOpt('tab_margin'),faviconOpt('tab_radius'));
	}
}

/**
 * @describe redraw every preview canvas and the range/label read-outs.
 * @return void
 */
function faviconRefresh(){
	document.querySelectorAll('[data-fav-out]').forEach(function(el){
		el.textContent=faviconOpt(el.dataset.favOut);
	});
	let name=faviconOpt('app_name')||'';
	let shortname=faviconOpt('short_name')||name;
	document.querySelectorAll('[data-fav-name]').forEach(function(el){el.textContent=name;});
	document.querySelectorAll('[data-fav-short]').forEach(function(el){el.textContent=shortname;});
	if(!faviconState.img){return;}
	let map={tab:['tab',32],tab16:['tab',16],tab96:['tab',96],apple:['apple',180],manifest:['manifest',192],manifest512:['manifest',512]};
	let cache={};
	document.querySelectorAll('[data-fav-preview]').forEach(function(cv){
		let m=map[cv.dataset.favPreview];
		if(!m){return;}
		let key=m[0]+m[1];
		if(!cache[key]){cache[key]=faviconKind(m[0],m[1]);}
		let ctx=cv.getContext('2d');
		ctx.clearRect(0,0,cv.width,cv.height);
		ctx.imageSmoothingEnabled=true;
		ctx.imageSmoothingQuality='high';
		ctx.drawImage(cache[key],0,0,cv.width,cv.height);
	});
}

/**
 * @describe load the chosen master file (SVG or raster) into faviconState.
 * @param file File
 * @return void
 */
function faviconLoadFile(file){
	if(!file){return;}
	let note=document.getElementById('favicon_master_note');
	let isSvg=file.type=='image/svg+xml' || /\.svg$/i.test(file.name);
	let reader=new FileReader();
	reader.onload=function(){
		let url;
		let svgText='';
		if(isSvg){
			svgText=reader.result;
			//an SVG without width/height has no intrinsic size in an <img> (draws as 0x0 or 300x150)
			let doc=new DOMParser().parseFromString(svgText,'image/svg+xml');
			let svg=doc.documentElement;
			if(!svg || svg.nodeName.toLowerCase()!='svg'){
				note.innerHTML='<span class="w_danger">That file is not a valid SVG.</span>';
				return;
			}
			let vb=(svg.getAttribute('viewBox')||'').trim().split(/[\s,]+/).map(parseFloat);
			let w=parseFloat(svg.getAttribute('width'));
			let h=parseFloat(svg.getAttribute('height'));
			if(vb.length==4 && vb[2]>0 && vb[3]>0){
				let s=1024/Math.max(vb[2],vb[3]);
				svg.setAttribute('width',vb[2]*s);
				svg.setAttribute('height',vb[3]*s);
			}
			else if(!(w>0 && h>0)){
				svg.setAttribute('width',1024);
				svg.setAttribute('height',1024);
			}
			let blob=new Blob([new XMLSerializer().serializeToString(svg)],{type:'image/svg+xml'});
			url=URL.createObjectURL(blob);
		}
		else{
			url=reader.result;
		}
		let img=new Image();
		img.onload=function(){
			faviconState={img:img,isSvg:isSvg,svgText:svgText,w:img.naturalWidth,h:img.naturalHeight};
			let msgs=[];
			//escape the name - it is shown as html below
			let fname=document.createElement('span');
			fname.textContent=file.name;
			msgs.push(fname.innerHTML+' - '+(isSvg?'SVG (vector)':img.naturalWidth+' x '+img.naturalHeight+' px'));
			if(!isSvg && Math.min(img.naturalWidth,img.naturalHeight)<512){msgs.push('<span class="w_warning">Smaller than 512px - the large icons will be upscaled and look soft.</span>');}
			if(img.naturalWidth!=img.naturalHeight){msgs.push('<span class="w_warning">Not square - it will be centered with empty space on the short sides.</span>');}
			if(!isSvg){msgs.push('No SVG master, so favicon.svg will not be generated.');}
			note.innerHTML=msgs.join('<br />');
			document.getElementById('favicon_drop_preview').innerHTML='';
			let thumb=new Image();
			thumb.src=url;
			document.getElementById('favicon_drop_preview').appendChild(thumb);
			document.getElementById('favicon_drop_label').innerHTML='<b>Click to choose a different image</b>';
			document.getElementById('favicon_svg_opts').style.display=isSvg?'flex':'none';
			document.querySelectorAll('[data-fav-needs-image]').forEach(function(el){el.disabled=false;});
			document.querySelectorAll('[data-fav-hint-noimage]').forEach(function(el){el.style.display='none';});
			faviconRefresh();
		};
		img.onerror=function(){
			note.innerHTML='<span class="w_danger">Could not read that image.</span>';
		};
		img.src=url;
	};
	if(isSvg){reader.readAsText(file);}
	else{reader.readAsDataURL(file);}
}

/**
 * @describe pack all rendered PNGs (and the SVG source) into the form and AJAX-post it.
 * @param frm HTMLFormElement
 * @return false
 */
function faviconSubmit(frm){
	if(!faviconState.img){
		wacss.toast('Choose a master image first');
		return false;
	}
	let outs={png16:['tab',16],png32:['tab',32],png48:['tab',48],png96:['tab',96],png180:['apple',180],png192:['manifest',192],png512:['manifest',512]};
	for(let field in outs){
		frm.elements[field].value=faviconKind(outs[field][0],outs[field][1]).toDataURL('image/png');
	}
	frm.elements['svg_source'].value=faviconState.isSvg?faviconState.svgText:'';
	return wacss.ajaxPost(frm,'favicon_results');
}

/**
 * @describe wire up the file picker, drag-and-drop, and live preview refresh.
 * @return void
 */
function faviconInit(){
	let frm=document.getElementById('favicon_form');
	if(!frm){return;}
	document.getElementById('favicon_file').addEventListener('change',function(){
		faviconLoadFile(this.files[0]);
	});
	let drop=document.getElementById('favicon_drop');
	['dragenter','dragover'].forEach(function(ev){
		drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.add('is-over');});
	});
	['dragleave','drop'].forEach(function(ev){
		drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.remove('is-over');});
	});
	drop.addEventListener('drop',function(e){
		if(e.dataTransfer.files.length){faviconLoadFile(e.dataTransfer.files[0]);}
	});
	frm.addEventListener('input',faviconRefresh);
	frm.addEventListener('change',faviconRefresh);
	faviconRefresh();
}
faviconInit();
