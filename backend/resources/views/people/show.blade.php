@extends('layouts.app')
@section('title', $person->name ?? '未命名人物')
@section('content')
<div class="card">
  <div class="row" style="gap:16px;">
    @if ($faceThumb?->thumb_path)
      <img src="{{ route('face.thumb', $faceThumb) }}" alt="" style="width:72px;height:72px;border-radius:50%;object-fit:cover;border:1px solid var(--line);">
    @else
      <div class="avatar g4" style="width:72px;height:72px;font-size:26px;">?</div>
    @endif
    <div style="flex:1;">
      <div style="font-weight:700;font-size:18px;">{{ $person->name ?? '未命名人物 #' . $person->id }}</div>
      <div class="muted">共 {{ $media->count() }} 项已关联媒体 · 命名后所有照片/视频/人脸关联保持不变</div>
    </div>
  </div>

  <h3 style="margin:16px 0 6px;">重命名</h3>
  <form method="POST" action="{{ route('people.rename', $person) }}" class="row" style="gap:8px;">
    @csrf
    @method('PATCH')
    <input type="text" name="name" value="{{ old('name', $person->name) }}" maxlength="50" required
           placeholder="输入人物名称（1–50 字）" style="flex:1;min-width:200px;padding:10px 12px;border:1px solid var(--line);border-radius:10px;">
    <button class="btn" type="submit">保存</button>
    <a class="btn secondary" href="{{ route('people') }}">返回列表</a>
  </form>
  @if ($errors->has('name'))
    <p class="muted" style="color:var(--err);margin-top:8px;">{{ $errors->first('name') }}</p>
  @endif
</div>

<div class="card">
  <h2>关联的媒体</h2>
  <div class="grid rich">
    @forelse ($media as $m)
      <a class="tile" href="{{ route('media.show', $m) }}">
        @if ($m->thumb_path || $m->cover_path)
          <img class="ph" src="{{ route('media.thumb', $m) }}" loading="lazy" style="object-fit:cover;width:100%;height:100%;" alt="">
        @else
          <div class="ph g2" style="display:flex;align-items:center;justify-content:center;color:#fff;">处理中</div>
        @endif
      </a>
    @empty
      <p class="muted">暂无关联媒体。</p>
    @endforelse
  </div>
</div>
@endsection
