@extends('layouts.app')
@section('title', '人物')
@section('content')
<div class="card"><h2 style="margin:0;">识别到 {{ $people->count() }} 组人物（点击查看 TA 出现的照片和视频）</h2></div>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:14px 10px;">
  @forelse ($people as $p)
    <a class="pcard" href="{{ route('albums.show', ['type' => 'person', 'key' => $p->id]) }}" style="text-align:center;">
      @if ($covers[$p->id]->coverFace?->thumb_path)
        <img src="{{ route('face.thumb', $covers[$p->id]->coverFace) }}" alt=""
             style="width:100%;aspect-ratio:1;border-radius:50%;object-fit:cover;border:1px solid var(--line);">
      @else
        <div class="avatar g4" style="font-size:20px;">?</div>
      @endif
      <div class="name" style="font-size:13px;margin-top:6px;font-weight:600;">{{ $p->name ?? '未命名 ' . $p->id }}</div>
      <div class="cnt muted" style="font-size:12px;">{{ $p->photos }} 照片 · {{ $p->videos }} 视频</div>
    </a>
  @empty
    <div class="card">还没有识别到人脸。上传照片后等待 Worker 处理完成。</div>
  @endforelse
</div>
@endsection
