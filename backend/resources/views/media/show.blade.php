@extends('layouts.app')
@section('title', '媒体详情')
@section('content')
<div class="card">
  @if ($media->type === 'video')
    @if ($media->playable)
      <video controls preload="metadata" style="width:100%;border-radius:10px;background:#000;" poster="{{ $media->thumb_path ? route('media.thumb', $media) : '' }}">
        <source src="{{ route('media.file', $media) }}" type="{{ $media->mime }}">
      </video>
    @else
      <div class="g9" style="aspect-ratio:16/9;border-radius:10px;display:flex;align-items:center;justify-content:center;color:#fff;font-size:34px;">🎬</div>
    @endif
    <div class="row spread" style="margin-top:10px;">
      <div>
        <div style="font-weight:700;">{{ $media->name }}</div>
        <div class="muted">
          {{ $media->taken_at?->format('Y-m-d H:i') ?? '时间未知' }}
          @if ($media->duration_sec) · {{ gmdate('i:s', $media->duration_sec) }} @endif
          @if ($media->width) · {{ $media->width }}×{{ $media->height }} @endif
          · {{ number_format($media->size / 1048576, 1) }} MB
        </div>
      </div>
      <a class="btn secondary" style="padding:6px 14px;" href="{{ route('media.file', $media) }}" download>⬇ 下载原片</a>
    </div>
    @unless ($media->playable)
      <p class="muted" style="margin-top:6px;">该格式（{{ $media->mime }}）暂不支持在线播放，已保留原文件可下载。</p>
    @endunless
  @else
    <a href="{{ route('media.file', $media) }}" target="_blank">
      <img src="{{ $media->thumb_path ? route('media.thumb', $media) : route('media.file', $media) }}" style="width:100%;border-radius:10px;" alt="{{ $media->name }}">
    </a>
    <div class="row spread" style="margin-top:10px;">
      <div style="font-weight:700;">{{ $media->name }}</div>
      <div class="muted">{{ $media->taken_at?->format('Y-m-d H:i') ?? '时间未知' }} @if($media->gps_lat) · 📍{{ $media->gps_lat }},{{ $media->gps_lng }} @endif</div>
    </div>
  @endif
</div>

@if ($media->type === 'video' && $media->frames->count())
<div class="card">
  <h2>抽帧时间轴 <span class="badge info">5–10s 自适应 + 场景补帧</span></h2>
  <div class="frame-strip">
    @foreach ($media->frames as $f)
      <a class="frame" href="{{ route('media.show', $media) }}#frame{{ $f->id }}">
        <div class="fh" style="background:#000 url('{{ route('frame.thumb', $f) }}') center/cover no-repeat;">
          <span class="tag" style="position:absolute;left:4px;bottom:4px;color:#fff;font-size:11px;background:rgba(0,0,0,.55);padding:1px 5px;border-radius:4px;">{{ gmdate('i:s', (int) $f->seconds) }}</span>
        </div>
        <div class="ft">{{ $f->source === 'scene' ? '场景补帧' : '基础帧' }}</div>
      </a>
    @endforeach
  </div>
</div>
@endif

<div class="card">
  <h2>出现人物 <span class="badge info">全部关联到本{{ $media->type === 'video' ? '视频（含抽帧）' : '照片' }}</span></h2>
  <div class="row" style="gap:14px;">
    @forelse ($media->people as $p)
      <a href="{{ route('albums.show', ['type' => 'person', 'key' => $p->id]) }}" style="text-align:center;">
        <div class="avatar sm g4" style="font-size:14px;">{{ mb_substr($p->name ?? '?', 0, 1) }}</div>
        <div class="muted" style="font-size:11px;margin-top:4px;">{{ $p->name ?? '未命名' }}</div>
      </a>
    @empty
      <span class="muted">等待 AI Worker 识脸（任务队列中或本张无人脸）</span>
    @endforelse
  </div>
</div>

<div class="card note-panel">
  <h2>备注</h2>
  <form method="POST" action="{{ route('media.note.store', $media) }}">
    @csrf
    <div class="field"><label>标题</label><input name="title" value="{{ old('title', $media->note?->title) }}"></div>
    <div class="field"><label>备注正文</label><textarea name="body" rows="4" style="width:100%;border:1px solid var(--line);border-radius:10px;padding:10px;">{{ old('body', $media->note?->body) }}</textarea></div>
    <div class="field"><label>标签（逗号分隔）</label><input name="tags" value="{{ old('tags', $media->tags->pluck('name')->implode(',')) }}"></div>
    <div class="field"><label>地点</label><input name="location" value="{{ old('location', $media->note?->location) }}" placeholder="如：杭州 · 家"></div>
    <div class="field"><label>人物说明</label><input name="people_note" value="{{ old('people_note', $media->note?->people_note) }}" placeholder="如：宝宝：第一次站立；老婆：在旁边鼓励"></div>
    <div class="row">
      <select name="edit_state" class="badge" style="padding:8px;border-radius:10px;border:1px solid var(--line);">
        @foreach (['ai_draft' => 'AI 草稿', 'editing' => '编辑中', 'confirmed' => '已人工确认'] as $k => $v)
          <option value="{{ $k }}" @if(($media->note?->edit_state ?? 'ai_draft') === $k) selected @endif>{{ $v }}</option>
        @endforeach
      </select>
      <button class="btn" type="submit">保存备注</button>
      <span class="badge {{ ($media->note?->edit_state ?? 'ai_draft') === 'confirmed' ? 'ok' : 'warn' }}">{{ ['ai_draft'=>'AI 草稿','editing'=>'编辑中','confirmed'=>'已人工确认'][$media->note?->edit_state ?? 'ai_draft'] }}</span>
    </div>
  </form>
</div>
@endsection
