@extends('layouts.app')
@section('title', '全景漫游')
@section('content')
<div class="proto-note">🏞️ 沉浸式全景漫游（真实 CC0 实拍全景，来源与授权见 <b>proto-assets/pano/ASSETS.md</b>）。点击 <b>✦ 热点</b> 移动；书架热点打开<b>真实相册书列</b>，点击书本进入翻页阅读器。</div>
<div id="vrstage" style="position:relative;height:min(72vh,640px);border-radius:14px;overflow:hidden;border:1px solid var(--line);background:#0e0b08;touch-action:none;">
  <div id="webglfail" style="display:none;position:absolute;inset:0;z-index:10;background:#0e0b08;color:#f0e6cf;align-items:center;justify-content:center;text-align:center;">
    <div>⚠️ 浏览器不支持 WebGL。<br><br><a href="{{ route('timeline') }}" style="color:#ffd479;">→ 使用 2D 时间线入口</a></div>
  </div>
  <div id="loadOv" style="position:absolute;inset:0;z-index:9;background:#0e0b08;color:#f0e6cf;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;">
    <div style="font-size:30px;">🏛️</div><div id="loadTxt">正在进入照片图书馆…</div>
  </div>
  <div class="vhud" id="sceneName" style="position:absolute;top:10px;left:10px;z-index:6;background:rgba(0,0,0,.55);color:#ffe9bd;font-weight:700;font-size:14px;padding:8px 16px;border-radius:999px;">外景</div>
  <div id="vrBack" style="position:absolute;top:52px;left:10px;z-index:6;display:none;">
    <button id="backBtn" style="border:none;background:rgba(255,255,255,.92);border-radius:999px;padding:7px 15px;font-size:13px;font-weight:600;cursor:pointer;">← 返回</button>
  </div>
  <div id="vrHint" style="position:absolute;left:50%;bottom:12px;transform:translateX(-50%);z-index:6;background:rgba(0,0,0,.55);color:#fff;font-size:13px;padding:7px 16px;border-radius:999px;">🖱️ 拖动环视 · 点击 ✦ 热点前进</div>
  <div id="fade" style="position:absolute;inset:0;background:#0e0b08;opacity:0;pointer-events:none;transition:opacity .3s;z-index:8;"></div>
  <div id="panoWarn" style="display:none;position:absolute;left:50%;top:56px;transform:translateX(-50%);z-index:7;background:rgba(217,119,6,.92);color:#fff;font-size:12px;padding:6px 14px;border-radius:999px;"></div>
  <!-- 真实相册书列（2D 覆盖层） -->
  <div id="albumOverlay" style="display:none;position:absolute;inset:0;z-index:9;background:rgba(10,8,5,.86);overflow-y:auto;padding:22px;">
    <div style="max-width:860px;margin:0 auto;">
      <div class="row spread" style="margin-bottom:14px;">
        <div id="ovTitle" style="color:#ffe9bd;font-weight:700;font-size:17px;">选择一本相册书</div>
        <button id="ovClose" style="border:none;background:rgba(255,255,255,.9);border-radius:999px;padding:6px 14px;font-weight:700;cursor:pointer;">✕ 关闭</button>
      </div>
      <div id="ovTabs" class="row" style="gap:8px;margin-bottom:14px;"></div>
      <div id="ovBooks" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px;"></div>
    </div>
  </div>
</div>

@php
$vrData = [
  'albums' => [
    'year' => $yearAlbums->values()->toArray(),
    'person' => $peopleAlbums->values()->toArray(),
    'location' => $locationAlbums->values()->toArray(),
  ],
  'pano' => [
    'exterior' => asset('proto-assets/pano/pano-exterior.jpg'),
    'hall' => asset('proto-assets/pano/pano-hall.jpg'),
    'shelf' => asset('proto-assets/pano/pano-shelf.jpg'),
  ],
];
@endphp

<script src="{{ asset('proto-assets/vendor/three.min.js') }}"></script>
<script>
(function(){
'use strict';
var DATA = @json($vrData);
function fail(){ document.getElementById('webglfail').style.display='flex'; document.getElementById('loadOv').style.display='none'; }
if(!window.THREE){ fail(); return; }
try{ var tc=document.createElement('canvas'); if(!(tc.getContext('webgl')||tc.getContext('experimental-webgl'))){ fail(); return; } }catch(e){ fail(); return; }
var MOBILE = matchMedia('(max-width:719px)').matches;
var stage=document.getElementById('vrstage');
var renderer; try{ renderer=new THREE.WebGLRenderer({antialias:!MOBILE}); }catch(e){ fail(); return; }
renderer.setPixelRatio(Math.min(devicePixelRatio||1, MOBILE?1:2));
renderer.setSize(stage.clientWidth, stage.clientHeight);
renderer.outputEncoding=THREE.sRGBEncoding;
stage.appendChild(renderer.domElement);
function fit(){ camera.aspect=stage.clientWidth/stage.clientHeight; camera.updateProjectionMatrix(); renderer.setSize(stage.clientWidth,stage.clientHeight); }

var scene=new THREE.Scene();
var camera=new THREE.PerspectiveCamera(75, stage.clientWidth/stage.clientHeight, 0.1, 200);
var R=50;
var sphere=new THREE.Mesh(new THREE.SphereGeometry(R,64,40), new THREE.MeshBasicMaterial({color:0x222222,side:THREE.BackSide}));
// 相机放球心稍偏移，避免原点 lookAt 数值退化；内壁用 BackSide 明确可见
var group=new THREE.Group(); group.rotation.y=-Math.PI/2; group.add(sphere); scene.add(group);
function setPano(t){ sphere.material.map=t; sphere.material.needsUpdate=true; } // 换图必须 needsUpdate，否则已编译材质不生效 → 黑屏

// ---- 场景配置：热点 action: scene名 / 'albums:year' 等 ----
// yaw0: 进入场景时初始朝向（对准照片中的主体特征）；热点 u = (0.5 - 图内经度) mod 1，v = 图内纵向占比（自顶部）
var SCENES={
  exterior:{name:'外景 · 照片图书馆',pano:'exterior',yaw0:-0.63,hint:'🚪 点击大门进入',back:null,hotspots:[
    {u:.40,v:.52,icon:'🚪',label:'推开大门 进入',action:'hall'}]},
  hall:{name:'大厅 · 藏书区',pano:'hall',yaw0:-2.64,hint:'🏛️ 点击书架热点，取阅真实相册',back:'exterior',hotspots:[
    {u:.08,v:.55,icon:'↩',label:'出口',action:'exterior'},
    {u:.37,v:.55,icon:'📅',label:'年份书架',action:'albums:year'},
    {u:.65,v:.55,icon:'📍',label:'地点书架',action:'albums:location'},
    {u:.85,v:.52,icon:'👥',label:'人物书架',action:'albums:person'}]},
  shelf:{name:'阅读区 · 取阅',pano:'shelf',yaw0:-1.07,hint:'📖 点击热点打开真实相册',back:'hall',hotspots:[
    {u:.28,v:.52,icon:'↩',label:'回大厅',action:'hall'},
    {u:.33,v:.55,icon:'📖',label:'相册书列',action:'albums:year'},
    {u:.66,v:.48,icon:'📖',label:'人物相册',action:'albums:person'}]}
};
function hotspotTex(icon,label){
  var c=document.createElement('canvas');c.width=256;c.height=132;var g=c.getContext('2d');
  g.fillStyle='rgba(255,212,121,.95)';g.beginPath();g.arc(128,42,34,0,Math.PI*2);g.fill();
  g.strokeStyle='rgba(255,255,255,.95)';g.lineWidth=5;g.stroke();
  g.font='34px sans-serif';g.textAlign='center';g.textBaseline='middle';g.fillStyle='#3a2c14';g.fillText(icon,128,44);
  g.fillStyle='rgba(14,11,8,.78)';var w=label.length*17+26;
  g.fillRect(128-w/2,84,w,38);
  g.fillStyle='#ffe9bd';g.font='bold 20px sans-serif';g.fillText(label,128,104);
  var t=new THREE.CanvasTexture(c);t.encoding=THREE.sRGBEncoding;return t;
}
function uvToDir(u,v){var phi=u*Math.PI*2,theta=v*Math.PI;return new THREE.Vector3(Math.cos(phi)*Math.sin(theta),Math.cos(theta),Math.sin(phi)*Math.sin(theta));}
var sprites=[];
function buildHotspots(state){
  sprites.forEach(function(s){group.remove(s);});sprites=[];
  SCENES[state].hotspots.forEach(function(h){
    var sp=new THREE.Sprite(new THREE.SpriteMaterial({map:hotspotTex(h.icon,h.label),depthTest:false,transparent:true}));
    sp.position.copy(uvToDir(h.u,h.v).multiplyScalar(R*0.62));
    sp.scale.set(7,3.6,1);sp.userData.hs=h;group.add(sp);sprites.push(sp);
  });
}

// ---- 状态机 ----
var state='exterior',switching=false,fade=document.getElementById('fade');
function apply(s){
  state=s;
  document.getElementById('sceneName').textContent=SCENES[s].name;
  document.getElementById('vrHint').textContent=SCENES[s].hint;
  document.getElementById('vrBack').style.display=SCENES[s].back?'':'none';
}
document.getElementById('backBtn').onclick=function(){ var t=SCENES[state].back; if(t&&!switching) go(t); };
function go(s){
  if(switching)return;switching=true;fade.classList.add('on');
  setTimeout(function(){
    buildHotspots(s);
    setPano(panos[SCENES[s].pano]||null);
    if(!panos[SCENES[s].pano]){ warnEl.style.display=''; warnEl.textContent='⚠️「'+SCENES[s].name+'」全景加载失败，已显示替代画面'; }
    yaw=SCENES[s].yaw0||0;pitch=0;vyaw=vpitch=0;
    yaw=0;pitch=0;vyaw=vpitch=0;
    apply(s);
    setTimeout(function(){fade.classList.remove('on');switching=false;},120);
  },300);
}

// ---- 环视控制 ----
var yaw=0,pitch=0,vyaw=0,vpitch=0,dragging=false,lastX=0,lastY=0,fov=75,pinchD=0,downPos=null;
function clampPitch(p){return Math.max(-1.1,Math.min(1.1,p));}
renderer.domElement.addEventListener('pointerdown',function(e){dragging=true;lastX=e.clientX;lastY=e.clientY;vyaw=vpitch=0;downPos={x:e.clientX,y:e.clientY};renderer.domElement.setPointerCapture(e.pointerId);});
renderer.domElement.addEventListener('pointermove',function(e){
  if(e.pointerType==='touch'&&pinchD)return;
  if(!dragging)return;
  var dx=e.clientX-lastX,dy=e.clientY-lastY;lastX=e.clientX;lastY=e.clientY;
  vyaw=dx*0.0022*(fov/75);vpitch=dy*0.0022*(fov/75);
  yaw+=vyaw;pitch=clampPitch(pitch+vpitch);
});
renderer.domElement.addEventListener('pointerup',function(e){
  if(!dragging)return;dragging=false;
  var moved=downPos?Math.hypot(e.clientX-downPos.x,e.clientY-downPos.y):99;downPos=null;
  if(moved>18)return;
  // 点击热点
  var r=renderer.domElement.getBoundingClientRect();
  var ndc=new THREE.Vector2(((e.clientX-r.left)/r.width)*2-1,-((e.clientY-r.top)/r.height)*2+1);
  var ray=new THREE.Raycaster();ray.setFromCamera(ndc,camera);
  var hits=ray.intersectObjects(sprites);
  if(!hits.length)return;
  var h=hits[0].object.userData.hs;
  if(h.action.indexOf('albums:')===0){openAlbums(h.action.split(':')[1]);return;}
  go(h.action);
});
renderer.domElement.addEventListener('touchstart',function(e){if(e.touches.length===2){pinchD=Math.hypot(e.touches[0].clientX-e.touches[1].clientX,e.touches[0].clientY-e.touches[1].clientY);dragging=false;}},{passive:true});
renderer.domElement.addEventListener('touchmove',function(e){
  if(e.touches.length===2&&pinchD){var d=Math.hypot(e.touches[0].clientX-e.touches[1].clientX,e.touches[0].clientY-e.touches[1].clientY);
  fov=Math.max(40,Math.min(95,fov*pinchD/d));pinchD=d;camera.fov=fov;camera.updateProjectionMatrix();}
},{passive:true});
renderer.domElement.addEventListener('touchend',function(){pinchD=0;},{passive:true});
renderer.domElement.addEventListener('wheel',function(e){e.preventDefault();fov=Math.max(40,Math.min(95,fov+e.deltaY*0.03));camera.fov=fov;camera.updateProjectionMatrix();},{passive:false});

// ---- 真实相册书列 ----
function openAlbums(kind){
  var ov=document.getElementById('albumOverlay');
  document.getElementById('ovTitle').textContent={year:'📅 年份相册',person:'👥 人物相册',location:'📍 地点相册'}[kind];
  var tabs=document.getElementById('ovTabs');tabs.innerHTML='';
  ['year','person','location'].forEach(function(k){
    var b=document.createElement('button');
    b.textContent={year:'📅 年份',person:'👥 人物',location:'📍 地点'}[k];
    b.style.cssText='border:none;border-radius:999px;padding:7px 14px;font-weight:600;cursor:pointer;background:'+(k===kind?'#eef4ff':'#f0f2f5')+';color:'+(k===kind?'#2563eb':'#6b7280')+';';
    b.onclick=function(){openAlbums(k);};
    tabs.appendChild(b);
  });
  var books=document.getElementById('ovBooks');books.innerHTML='';
  var list=DATA.albums[kind]||[];
  if(!list.length){books.innerHTML='<div class="muted" style="color:#cbbfa2;">这个分区还没有相册。先去<a href="/upload" style="color:#ffd479;">上传</a>并等 Worker 处理完成。</div>';}
  list.forEach(function(a){
    var el=document.createElement('a');
    el.href='/albums/'+kind+'/'+encodeURIComponent(a.key);
    el.style.cssText='background:linear-gradient(135deg,#b0485a,#7a2f3d);color:#fff;border-radius:10px;padding:14px;display:block;box-shadow:0 4px 10px rgba(0,0,0,.4);transform:perspective(600px) rotateY(-8deg);transition:transform .2s;';
    el.onmouseenter=function(){el.style.transform='perspective(600px) rotateY(-2deg) translateY(-3px)';};
    el.onmouseleave=function(){el.style.transform='perspective(600px) rotateY(-8deg)';};
    el.innerHTML='<div style="font-weight:700;font-size:14px;">📖 '+a.label+'</div><div style="font-size:12px;opacity:.85;margin-top:4px;">'+a.count+' 项 · 点击翻开</div>';
    books.appendChild(el);
  });
  ov.style.display='block';
}
document.getElementById('ovClose').onclick=function(){document.getElementById('albumOverlay').style.display='none';};

// ---- 加载 ----
var panos={};
var warnEl=document.getElementById('panoWarn');
var loadTxt=document.getElementById('loadTxt');
var keys=['exterior','hall','shelf'];var doneN=0;
var failed=[];
Promise.all(keys.map(function(k){
  return new Promise(function(res){
    var done=false;
    var finish=function(t){ if(done)return; done=true; if(!t)failed.push(k); else {t.encoding=THREE.sRGBEncoding; doneN++; loadTxt.textContent='加载全景 '+doneN+'/3…';} res([k,t]); };
    new THREE.TextureLoader().load(DATA.pano[k], finish, undefined, function(){ finish(null); });
    setTimeout(function(){ if(!done){ finish(null); } }, 15000); // 15s 超时兜底，绝不让加载遮罩挂死
  });
})).then(function(ps){
  ps.forEach(function(pt){panos[pt[0]]=pt[1];});
  var tex=panos.exterior||panos.hall||panos.shelf||null;
  if(!tex){
    // 全部贴图失败：给出明确提示 + 2D 入口，不留黑画布
    document.getElementById('loadTxt').innerHTML='⚠️ 全景图加载失败（网络或资源缺失）<br><a href="/timeline" style="color:#ffd479;">→ 使用 2D 时间线入口</a>';
    document.querySelector('#loadBar')&&document.getElementById('loadBar').remove();
    return;
  }
  setPano(tex);
  if(failed.length){ warnEl.style.display=''; warnEl.textContent='⚠️ 部分全景加载失败：'+failed.join('、')+'（切换到该场景时显示替代画面）'; }
  buildHotspots('exterior');apply('exterior');
  yaw=SCENES.exterior.yaw0||0;
  document.getElementById('loadOv').style.display='none';
  var clock=new THREE.Clock();
  renderer.setAnimationLoop(function(){
    var dt=Math.min(clock.getDelta(),0.05);
    if(!dragging&&(Math.abs(vyaw)>0.0001||Math.abs(vpitch)>0.0001)){yaw+=vyaw;pitch=clampPitch(pitch+vpitch);vyaw*=0.94;vpitch*=0.94;}
    camera.fov=fov;camera.updateProjectionMatrix();
    var d=new THREE.Vector3(Math.sin(yaw)*Math.cos(pitch),Math.sin(pitch),-Math.cos(yaw)*Math.cos(pitch));
    camera.lookAt(d);
    renderer.render(scene,camera);
  });
});
window.addEventListener('resize',fit);
})();
</script>
@endsection
