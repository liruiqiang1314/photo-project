@extends('layouts.app')
@section('title', $title)
@section('content')
<div class="row spread" style="margin-bottom:12px;">
  <div>
    <div style="font-weight:700;font-size:16px;">📖 {{ $title }}（{{ $items->count() }} 项）</div>
    <a class="muted" href="{{ route('vr') }}" style="color:var(--brand2);">← 返回图书馆</a>
  </div>
  <div class="viewtoggle" id="modeToggle">
    <button class="on" data-mode="page">📖 翻页</button>
    <button data-mode="grid">▦ 网格</button>
  </div>
</div>

<div id="reader" style="perspective:1400px;"></div>
<div class="bookctl" id="bookctl" style="display:flex;justify-content:center;align-items:center;gap:14px;padding:14px 0;">
  <button class="btn secondary" id="prevBtn">◀ 上一页</button>
  <span class="muted" id="pageInfo"></span>
  <button class="btn" id="nextBtn">下一页 ▶</button>
</div>
<div id="gridview" class="grid rich" style="display:none;">
  @foreach ($items as $it)
    <a class="tile" href="{{ route('media.show', $it['id']) }}">
      @if ($it['thumb'])<img class="ph" src="{{ $it['thumb'] }}" loading="lazy" style="object-fit:cover;width:100%;height:100%;" alt="">
      @else<div class="ph g2" style="display:flex;align-items:center;justify-content:center;color:#fff;">处理中</div>@endif
      @if ($it['video'])<span class="dur">{{ $it['video'] }}</span>@endif
    </a>
  @endforeach
</div>

<!-- 备注弹层 -->
<div class="modal-mask" id="noteMask">
  <div class="modal-card note-panel">
    <button class="modal-close" onclick="document.getElementById('noteMask').classList.remove('open')">✕</button>
    <div class="nhead"><span class="ntitle" id="nTitle">—</span><span class="badge" id="nState">—</span></div>
    <div class="nbody" id="nBody">—</div>
    <div style="margin-top:10px;"><span class="muted">标签：</span><span id="nTags"></span></div>
    <div style="margin-top:6px;"><span class="muted">地点：</span><span id="nLoc"></span></div>
    <div style="margin-top:6px;"><span class="muted">人物：</span><span id="nPeople"></span></div>
    <div style="margin-top:6px;"><span class="muted">人物说明：</span><span id="nPeopleNote" class="muted"></span></div>
    <div class="row" style="margin-top:14px;gap:8px;">
      <a class="btn" style="padding:7px 16px;" id="nEdit" href="#">✏️ 编辑备注</a>
      <a class="btn secondary" style="padding:7px 16px;" id="nOpen" href="#">查看原文件</a>
    </div>
  </div>
</div>

<script>
const ITEMS = @json($items);
const CSRF = document.querySelector('meta[name=csrf-token]').content;
let spread = 0; // 每 spread 2 张
const totalSpreads = Math.ceil(ITEMS.length / 2);

function render() {
  const rd = document.getElementById('reader');
  if (!ITEMS.length) { rd.innerHTML = '<div class="card">这个相册还没有处理完成的照片。</div>'; document.getElementById('bookctl').style.display='none'; return; }
  const L = ITEMS[spread*2], R = ITEMS[spread*2+1];
  const cell = it => it ? `
    <a class="page-photo" href="#" onclick="openNote(${it.id});return false;" style="display:block;position:relative;aspect-ratio:4/3;border-radius:8px;overflow:hidden;">
      ${it.thumb ? `<img src="${it.thumb}" style="width:100%;height:100%;object-fit:cover;">` : '<div style="width:100%;height:100%;background:#dfe3e8;display:flex;align-items:center;justify-content:center;color:#8892a0;">处理中</div>'}
      ${it.video ? `<span style="position:absolute;right:6px;bottom:6px;font-size:11px;color:#fff;background:rgba(0,0,0,.55);padding:1px 6px;border-radius:4px;">▶ ${it.video}</span>` : ''}
    </a>
    <div class="page-cap">${it.cap}</div>` : '';
  const pg = spread*2 + 1;
  rd.innerHTML = `
    <div class="spread" style="display:flex;gap:2px;transform:rotateX(2deg);">
      <div class="page3d left" style="flex:1;background:#fffdf8;border:1px solid #e8e2d4;padding:10px;border-radius:12px 2px 2px 12px;min-height:240px;">${cell(L)}<span class="pageno">第 ${pg} 页</span></div>
      <div class="page3d right" style="flex:1;background:#fffdf8;border:1px solid #e8e2d4;padding:10px;border-radius:2px 12px 12px 2px;min-height:240px;">${cell(R)}<span class="pageno">第 ${pg+1} 页</span></div>
    </div>`;
  document.getElementById('pageInfo').textContent = `第 ${pg}–${pg+1} 页 / 共 ${ITEMS.length} 项`;
  document.getElementById('prevBtn').disabled = spread === 0;
  document.getElementById('nextBtn').disabled = spread >= totalSpreads - 1;
}
document.getElementById('prevBtn').onclick = () => { if (spread > 0) { spread--; render(); } };
document.getElementById('nextBtn').onclick = () => { if (spread < totalSpreads - 1) { spread++; render(); } };
document.getElementById('modeToggle').addEventListener('click', e => {
  if (e.target.dataset.mode === 'grid') {
    document.getElementById('reader').style.display = 'none'; document.getElementById('bookctl').style.display = 'none';
    document.getElementById('gridview').style.display = 'grid';
  } else {
    document.getElementById('reader').style.display = ''; document.getElementById('bookctl').style.display = 'flex';
    document.getElementById('gridview').style.display = 'none';
  }
  document.querySelectorAll('#modeToggle button').forEach(b => b.classList.toggle('on', b === e.target));
});
async function openNote(id) {
  const r = await fetch(`/media/${id}/note`, { headers: { 'X-CSRF-TOKEN': CSRF } });
  const n = await r.json();
  document.getElementById('nTitle').textContent = n.title || '（无标题）';
  const st = document.getElementById('nState');
  st.textContent = { ai_draft: 'AI 草稿', editing: '编辑中', confirmed: '已人工确认' }[n.edit_state] || n.edit_state;
  st.className = 'badge ' + (n.edit_state === 'confirmed' ? 'ok' : n.edit_state === 'editing' ? 'info' : 'warn');
  document.getElementById('nBody').textContent = n.body || '（暂无备注，点「编辑备注」补一条吧）';
  document.getElementById('nTags').innerHTML = (n.tags || []).map(t => `<span class="chip">${t}</span>`).join('') || '—';
  document.getElementById('nLoc').innerHTML = n.location ? `<span class="chip loc">📍 ${n.location}</span>` : '—';
  document.getElementById('nPeople').innerHTML = (n.people || []).map(p => `<span class="chip person">${p.name}</span>`).join('') || '—';
  document.getElementById('nPeopleNote').textContent = n.people_note || '—';
  document.getElementById('nEdit').href = `/media/${id}`;
  document.getElementById('nOpen').href = `/media/${id}`;
  document.getElementById('noteMask').classList.add('open');
}
render();
</script>
@endsection
