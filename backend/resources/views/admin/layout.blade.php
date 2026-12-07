<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'NexusDMZ') · NexusDMZ</title>
<style>
  :root { --bg:#f6f7f9; --panel:#fff; --text:#16181d; --muted:#5f6673; --line:#e2e5ea; --accent:#e5483f; --accent-text:#fff; --nav:#0f1218; --nav-text:#d7dbe2; --ok:#1f8a4c; --warn:#b26a00; --bad:#c0392b; --code:#eef1f5; }
  @media (prefers-color-scheme: dark) { :root { --bg:#0b0d12; --panel:#141821; --text:#e8ebf0; --muted:#9aa3b2; --line:#252b36; --nav:#07090d; --code:#1c2230; } }
  * { box-sizing:border-box; }
  body { margin:0; font:14px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif; background:var(--bg); color:var(--text); }
  .shell { display:flex; min-height:100vh; }
  nav.side { width:200px; background:var(--nav); color:var(--nav-text); padding:18px 12px; flex-shrink:0; }
  nav.side .brand { font-weight:700; font-size:16px; margin:0 8px 18px; color:#fff; } nav.side .brand span { color:var(--accent); }
  nav.side a { display:block; color:var(--nav-text); text-decoration:none; padding:7px 10px; border-radius:6px; margin-bottom:2px; }
  nav.side a.on { background:var(--accent); color:var(--accent-text); } nav.side a:hover:not(.on) { background:#ffffff14; }
  nav.side form { margin-top:24px; }
  main { flex:1; padding:24px 28px; max-width:1100px; }
  h1 { font-size:20px; margin:0 0 16px; } h2 { font-size:15px; margin:24px 0 8px; }
  .card { background:var(--panel); border:1px solid var(--line); border-radius:10px; padding:16px; margin-bottom:16px; overflow-x:auto; }
  table { width:100%; border-collapse:collapse; } th,td { text-align:left; padding:8px 10px; border-bottom:1px solid var(--line); vertical-align:top; }
  th { color:var(--muted); font-weight:500; font-size:12px; text-transform:uppercase; letter-spacing:.03em; }
  tr:hover td { background:#00000006; }
  a { color:var(--accent); }
  input,select,textarea { font:inherit; color:inherit; background:var(--panel); border:1px solid var(--line); border-radius:6px; padding:7px 9px; }
  button,.btn { font:inherit; background:var(--accent); color:var(--accent-text); border:0; border-radius:6px; padding:7px 14px; cursor:pointer; text-decoration:none; display:inline-block; }
  button.ghost { background:transparent; color:var(--text); border:1px solid var(--line); } button.danger { background:var(--bad); }
  .muted { color:var(--muted); } .mono { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:12.5px; }
  code,.secret { font-family:ui-monospace,Menlo,monospace; background:var(--code); padding:2px 6px; border-radius:4px; user-select:all; }
  .flash { padding:10px 14px; border-radius:8px; margin-bottom:16px; border:1px solid var(--line); background:var(--panel); }
  .flash.err { border-color:var(--bad); color:var(--bad); } .flash.key { border-color:var(--warn); }
  .pill { display:inline-block; padding:1px 8px; border-radius:999px; font-size:12px; border:1px solid var(--line); }
  .pill.ok { color:var(--ok); border-color:var(--ok); } .pill.bad { color:var(--bad); border-color:var(--bad); } .pill.warn { color:var(--warn); border-color:var(--warn); }
  .row { display:flex; gap:8px; flex-wrap:wrap; align-items:end; } .row > label { display:flex; flex-direction:column; gap:4px; font-size:12px; color:var(--muted); }
  .stats { display:flex; gap:12px; flex-wrap:wrap; } .stats div { background:var(--panel); border:1px solid var(--line); border-radius:8px; padding:8px 14px; } .stats b { display:block; font-size:18px; }
  @media (max-width:720px) { .shell { flex-direction:column; } nav.side { width:auto; } main { padding:16px; } }
</style>
</head>
<body>
<div class="shell">
  @auth
  <nav class="side">
    <div class="brand">Nexus<span>DMZ</span></div>
    <a href="{{ route('admin.schools') }}" class="{{ request()->routeIs('admin.schools*') ? 'on' : '' }}">Schools</a>
    <a href="{{ route('admin.consoles') }}" class="{{ request()->routeIs('admin.consoles*') ? 'on' : '' }}">Consoles</a>
    <a href="{{ route('admin.people') }}" class="{{ request()->routeIs('admin.people*') ? 'on' : '' }}">People</a>
    <a href="{{ route('admin.audit') }}" class="{{ request()->routeIs('admin.audit') ? 'on' : '' }}">Audit log</a>
    <a href="{{ route('admin.password') }}" class="{{ request()->routeIs('admin.password') ? 'on' : '' }}">My password</a>
    <form method="post" action="{{ route('admin.logout') }}">@csrf<button class="ghost" style="color:var(--nav-text)">Sign out</button></form>
    <p class="muted" style="font-size:12px;margin:12px 8px">{{ auth()->user()->email }}</p>
  </nav>
  @endauth
  <main>
    @if (session('status'))<div class="flash">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="flash err">{{ $errors->first() }}</div>@endif
    @yield('content')
  </main>
</div>
</body>
</html>
