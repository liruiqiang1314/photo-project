@extends('layouts.app')
@section('title', '登录')
@section('content')
<div style="max-width:400px;margin:8vh auto 0;">
  <div class="card">
    <div style="text-align:center;margin-bottom:18px;">
      <div style="font-size:40px;">📷</div>
      <h1 style="font-size:19px;">photo-project</h1>
      <p class="muted">私人照片 & 视频库 · 人脸自动分类</p>
    </div>
    <form method="POST" action="{{ route('login.attempt') }}">
      @csrf
      <div class="field">
        <label>邮箱</label>
        <input type="email" name="email" value="{{ old('email') }}" required autofocus>
      </div>
      <div class="field">
        <label>密码</label>
        <input type="password" name="password" required>
      </div>
      <button class="btn block" type="submit">登 录</button>
      <p class="muted" style="margin-top:12px;text-align:center;">仅限本人使用 · 登录后可上传与查看</p>
    </form>
  </div>
</div>
@endsection
