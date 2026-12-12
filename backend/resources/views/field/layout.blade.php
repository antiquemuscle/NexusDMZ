<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'Instructor DMZ') · Instructor DMZ</title>
@include('admin._style')
<style>
  .fieldbar { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; background:var(--nav); color:var(--nav-text); padding:12px 20px; }
  .fieldbar .brand { font-weight:700; color:#fff; } .fieldbar .brand span { color:var(--accent); }
  .fieldmain { max-width:760px; margin:0 auto; padding:24px 16px; }
  .field-form p { margin:0 0 14px; } .field-form input { width:100%; min-height:44px; } .field-form button { min-height:44px; padding:0 20px; }
</style>
</head>
<body>
<header class="fieldbar">
  <div class="brand">Instructor <span>DMZ</span></div>
  @auth('instructor')
  <form method="post" action="/instructor/logout">@csrf<span style="margin-right:12px">{{ auth('instructor')->user()->name }}</span><button class="ghost" style="color:var(--nav-text)">Sign out</button></form>
  @endauth
</header>
<main class="fieldmain">
  @if (session('status'))<div class="flash">{{ session('status') }}</div>@endif
  @if ($errors->any())<div class="flash err">{{ $errors->first() }}</div>@endif
  @yield('content')
</main>
</body>
</html>
