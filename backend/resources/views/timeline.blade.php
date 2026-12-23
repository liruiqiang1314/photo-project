@extends('layouts.app')
@section('title', '时间线')
@section('content')
<div class="row spread" style="margin-bottom:10px;">
  <div class="row" style="gap:8px;">
    <span class="badge info">全部 {{ $counts['all'] }}</span>
    <span class="badge">照片 {{ $counts['photo'] }}</span>
    <span class="badge">视频 {{ $counts['video'] }}</span>
  </div>
  <a class="badge" href="{{ route('upload.page') }}">⬆ 上传新照片</a>
</div>

@forelse ($groups as $label => $items)
  <div class="day-head"><span>{{ $label }}</span><span class="muted">{{ $items->count() }} 项</span></div>
  <div class="grid rich">
    @foreach ($items as $m)
      <a class="tile" href="{{ route('media.show', $m) }}">
        @if ($m->thumb_path || $m->cover_path)
          <img class="ph" src="{{ route('media.thumb', $m) }}" loading="lazy" alt="" style="object-fit:cover;width:100%;height:100%;">
        @else
          <div class="ph {{ $m->type === 'video' ? 'g9' : 'g2' }}" style="display:flex;align-items:center;justify-content:center;color:#fff;">处理中…</div>
        @endif
        @if ($m->type === 'video' && $m->duration_sec)
          <span class="dur">{{ gmdate('i:s', $m->duration_sec) }}</span>
        @endif
      </a>
    @endforeach
  </div>
@empty
  <div class="card" style="text-align:center;padding:40px;">
    <div style="font-size:40px;">📭</div>
    <p>还没有照片。<a href="{{ route('upload.page') }}" style="color:var(--brand2);font-weight:600;">去上传第一张 →</a></p>
  </div>
@endforelse
@endsection
