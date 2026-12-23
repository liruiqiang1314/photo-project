@extends('layouts.app')
@section('title', '上传')
@section('content')
<div class="card">
  <h2>批量上传（分片 · 断点续传 · 自动去重）</h2>
  <input type="file" id="files" multiple accept="image/*,video/*" style="margin:12px 0;">
  <div id="queue"></div>
  <p class="muted">💡 支持 MP4/MOV/HEIC/JPG/PNG/WEBM。大文件自动分片（{{ env('CHUNK_SIZE_MB', 5) }}MB/片），失败自动重试 3 次，中断后重新选择文件可续传。内容相同的文件自动跳过。</p>
</div>

<script>
// ---- 增量 SHA-256（纯 JS，支持大文件分块计算） ----
const SHA256=(()=>{const K=[0x428a2f98,0x71374491,0xb5c0fbcf,0xe9b5dba5,0x3956c25b,0x59f111f1,0x923f82a4,0xab1c5ed5,0xd807aa98,0x12835b01,0x243185be,0x550c7dc3,0x72be5d74,0x80deb1fe,0x9bdc06a7,0xc19bf174,0xe49b69c1,0xefbe4786,0x0fc19dc6,0x240ca1cc,0x2de92c6f,0x4a7484aa,0x5cb0a9dc,0x76f988da,0x983e5152,0xa831c66d,0xb00327c8,0xbf597fc7,0xc6e00bf3,0xd5a79147,0x06ca6351,0x14292967,0x27b70a85,0x2e1b2138,0x4d2c6dfc,0x53380d13,0x650a7354,0x766a0abb,0x81c2c92e,0x92722c85,0xa2bfe8a1,0xa81a664b,0xc24b8b70,0xc76c51a3,0xd192e819,0xd6990624,0xf40e3585,0x106aa070,0x19a4c116,0x1e376c08,0x2748774c,0x34b0bcb5,0x391c0cb3,0x4ed8aa4a,0x5b9cca4f,0x682e6ff3,0x748f82ee,0x78a5636f,0x84c87814,0x8cc70208,0x90befffa,0xa4506ceb,0xbef9a3f7,0xc67178f2];
const rr=(x,n)=>(x>>>n)|(x<<(32-n));
return class{constructor(){this.h=[0x6a09e667,0xbb67ae85,0x3c6ef372,0xa54ff53a,0x510e527f,0x9b05688c,0x1f83d9ab,0x5be0cd19];this.buf=[];this.len=0;}
update(u8){for(const b of u8){this.buf.push(b);this.len++;if(this.buf.length===64){this._block(this.buf);this.buf=[];}}return this;}
_block(w){const h=this.h;const W=new Array(64);for(let i=0;i<16;i++)W[i]=(w[i*4]<<24)|(w[i*4+1]<<16)|(w[i*4+2]<<8)|w[i*4+3];
for(let i=16;i<64;i++){const s0=rr(W[i-15],7)^rr(W[i-15],18)^(W[i-15]>>>3);const s1=rr(W[i-2],17)^rr(W[i-2],19)^(W[i-2]>>>10);W[i]=(W[i-16]+s0+W[i-7]+s1)|0;}
let[a,b,c,d,e,f,g,hh]=h;for(let i=0;i<64;i++){const S1=rr(e,6)^rr(e,11)^rr(e,25);const ch=(e&f)^(~e&g);const t1=(hh+S1+ch+K[i]+W[i])|0;const S0=rr(a,2)^rr(a,13)^rr(a,22);const mj=(a&b)^(a&c)^(b&c);const t2=(S0+mj)|0;hh=g;g=f;f=e;e=(d+t1)|0;d=c;c=b;b=a;a=(t1+t2)|0;}
h[0]=(h[0]+a)|0;h[1]=(h[1]+b)|0;h[2]=(h[2]+c)|0;h[3]=(h[3]+d)|0;h[4]=(h[4]+e)|0;h[5]=(h[5]+f)|0;h[6]=(h[6]+g)|0;h[7]=(h[7]+hh)|0;}
hex(){let bitLen=this.len*8;this.update([0x80]);while(this.buf.length!==56)this.update([0]);
const hi=Math.floor(bitLen/4294967296),lo=bitLen>>>0;this.update(new Uint8Array([(hi>>>24)&255,(hi>>>16)&255,(hi>>>8)&255,hi&255,(lo>>>24)&255,(lo>>>16)&255,(lo>>>8)&255,lo&255]));
return this.h.map(x=>('00000000'+(x>>>0).toString(16)).slice(-8)).join('');}};})();

// ---- 上传队列 ----
const CSRF=document.querySelector('meta[name=csrf-token]').content;
const CHUNK_RETRY=3;
async function sha256File(file,onProg){
  const hasher=new SHA256();const step=4*1024*1024;
  for(let o=0;o<file.size;o+=step){hasher.update(new Uint8Array(await file.slice(o,o+step).arrayBuffer()));onProg&&onProg(Math.min(o+step,file.size)/file.size);}
  return hasher.hex();
}
function rowHTML(name,sub){return `<div class="qitem"><div class="qinfo"><div class="name">${name}</div><div class="sub">${sub||''}</div>
<div class="row"><div class="bar"><i style="width:0%"></i></div><span class="pct muted" style="white-space:nowrap;">0%</span><span class="st badge info">准备中</span></div></div></div>`;}
function setRow(el,pct,st,cls){el.querySelector('.bar i').style.width=pct+'%';el.querySelector('.pct').textContent=pct+'%';
if(st){const b=el.querySelector('.st');b.textContent=st;b.className='st badge '+(cls||'info');}}

// 文件名转义，防止注入破坏队列行 DOM
function esc(s){return String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}

document.getElementById('files').addEventListener('change',async e=>{
  for(const file of e.target.files){
    // 关键：先拿到行元素引用，再把它移动进 DOM（prepend 会移出原父节点，el.firstChild 会变 null）
    const holder=document.createElement('div');
    holder.innerHTML=rowHTML(esc(file.name),(file.size/1048576).toFixed(1)+' MB');
    const row=holder.firstElementChild;
    document.getElementById('queue').prepend(row);
    try{
      await uploadOne(file,row);
    }catch(err){
      setRow(row,100,'失败：'+(err&&err.message?err.message:'未知错误'),'err');
    }
  }
  e.target.value='';
});

async function uploadOne(file,el){
  setRow(el,0,'计算指纹…');
  const sha=await sha256File(file,p=>setRow(el,Math.round(p*20),'计算指纹…'));
  let r=await fetch('/uploads/init',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':CSRF},body:JSON.stringify({name:file.name,size:file.size,sha256:sha})});
  if(!r.ok)throw new Error('init失败 '+r.status);
  let data=await r.json();
  if(data.duplicate){setRow(el,100,'重复 · 已存在','warn');return;}
  const sid=data.session_id,cs=data.chunk_size,total=data.total_chunks;
  let received=new Set(data.received||[]);
  setRow(el,20,'上传中…');
  for(let i=0;i<total;i++){
    if(received.has(i))continue;                       // 断点续传：跳过已收分片
    const blob=file.slice(i*cs,Math.min((i+1)*cs,file.size));
    let ok=false;
    for(let t=0;t<CHUNK_RETRY&&!ok;t++){               // 失败重试
      try{
        const cr=await fetch(`/uploads/${sid}/chunk/${i}`,{method:'PUT',headers:{'Content-Type':'application/octet-stream','X-CSRF-TOKEN':CSRF},body:blob});
        ok=cr.ok;
        if(!ok)lastErr='分片 '+i+' HTTP '+cr.status;
      }catch(_){}
      if(!ok)await new Promise(s=>setTimeout(s,800*(t+1)));
    }
    if(!ok)throw new Error('分片 '+i+' 上传失败');
    received.add(i);
    setRow(el,20+Math.round(received.size/total*70),'上传中…');
  }
  const cr=await fetch(`/uploads/${sid}/complete`,{method:'POST',headers:{'Accept':'application/json','X-CSRF-TOKEN':CSRF}});
  if(!cr.ok){
    let msg='complete HTTP '+cr.status;
    try{const j=await cr.json();if(j&&j.error)msg+='：'+j.error;}catch(_){}
    throw new Error(msg);
  }
  const cd=await cr.json();
  if(cd.ok){setRow(el,100,'完成 ✓ 已进入处理队列','ok');}
  else if(cd.error==='missing_chunks'){setRow(el,90,'缺分片，可重新选择文件续传','warn');}
  else throw new Error(cd.error||'complete失败');
}
</script>
@endsection
