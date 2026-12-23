@extends('layouts.app')
@section('title', '人物')
@section('content')
<div class="card"><h2 style="margin:0;">识别到 {{ $people->count() }} 组人物（点击查看 TA 出现的照片和视频）</h2></div>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:14px 10px;">
  @forelse ($people as $p)
    <div class="pcard" style="text-align:center;">
      <a href="{{ route('albums.show', ['type' => 'person', 'key' => $p->id]) }}" style="display:block;">
        @php
          // 头像回退：cover_face_id → 该人物最新有缩略图的人脸；都无才显示问号（真实缺图）
          $coverFace = $covers[$p->id]->coverFace;
          if (!$coverFace?->thumb_path) {
            $coverFace = \App\Models\Face::where('person_id', $p->id)->whereNotNull('thumb_path')->orderByDesc('id')->first();
          }
        @endphp
        @if ($coverFace?->thumb_path)
          <img src="{{ route('face.thumb', $coverFace) }}" alt=""
               style="width:100%;aspect-ratio:1;border-radius:50%;object-fit:cover;border:1px solid var(--line);">
        @else
          <div class="avatar g4" style="font-size:20px;">?</div>
        @endif
        <div class="name" style="font-size:13px;margin-top:6px;font-weight:600;">
          {{ $p->name ?? '未命名人物 #' . $p->id }}
        </div>
        <div class="cnt muted" style="font-size:12px;">{{ $p->photos }} 照片 · {{ $p->videos }} 视频</div>
      </a>
      <a href="{{ route('people.show', $p) }}"
         style="display:inline-block;margin-top:6px;font-size:12px;color:var(--brand2);text-decoration:underline;">
        {{ $p->name ? '重命名' : '✏️ 命名' }}
      </a>
    </div>
  @empty
    <div class="card">还没有识别到人脸。上传照片后等待 Worker 处理完成。</div>
  @endforelse
</div>
@endsection
