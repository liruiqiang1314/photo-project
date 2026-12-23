<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'photo-project')</title>
<link rel="stylesheet" href="{{ asset('proto-assets/style.css') }}">
@stack('head')
</head>
<body>
<header class="topbar">
  <span class="logo">📷 {{ config('app.name', 'photo-project') }}</span>
  <nav>
    <a href="{{ route('vr') }}" @if(request()->routeIs('vr')) class="active" @endif>VR全景</a>
    <a href="{{ route('timeline') }}" @if(request()->routeIs('timeline')) class="active" @endif>时间线</a>
    <a href="{{ route('people') }}" @if(request()->routeIs('people')) class="active" @endif>人物</a>
    <a href="{{ route('upload.page') }}" @if(request()->routeIs('upload.*')) class="active" @endif>上传</a>
    <form method="POST" action="{{ route('logout') }}" style="display:inline;">
      @csrf
      <button type="submit" style="border:none;background:none;color:var(--ink2);cursor:pointer;font-size:14px;">退出</button>
    </form>
  </nav>
</header>
<div class="container">
  @if (session('ok'))<div class="proto-note" style="background:#e7f6ec;border-color:#16a34a;color:#14532d;">{{ session('ok') }}</div>@endif
  @if ($errors->any())<div class="proto-note" style="background:#fdeaea;border-color:#dc2626;color:#7f1d1d;">{{ $errors->first() }}</div>@endif
  @yield('content')
</div>
<nav class="bottom-nav">
  <a href="{{ route('vr') }}" @if(request()->routeIs('vr')) class="active" @endif><span class="ico">🌐</span>VR全景</a>
  <a href="{{ route('timeline') }}" @if(request()->routeIs('timeline')) class="active" @endif><span class="ico">🖼️</span>时间线</a>
  <a href="{{ route('people') }}" @if(request()->routeIs('people')) class="active" @endif><span class="ico">👥</span>人物</a>
  <a href="{{ route('upload.page') }}" @if(request()->routeIs('upload.*')) class="active" @endif><span class="ico">⬆️</span>上传</a>
</nav>
@stack('scripts')
</body>
</html>
