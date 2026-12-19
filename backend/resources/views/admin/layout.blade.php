<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'NexusDMZ') · NexusDMZ</title>
@include('admin._style')
</head>
<body>
<div class="shell">
  @auth
  <nav class="side">
    <div class="brand">Nexus<span>DMZ</span></div>
    @if (\App\Support\DmzKind::isInstructor())
    <div class="muted" style="font-size:11px;margin:0 8px 8px;text-transform:uppercase;letter-spacing:.05em">Instructor DMZ</div>
    @if (auth()->user()->allows('field.instructors'))
    <a href="{{ route('admin.instructors') }}" class="{{ request()->routeIs('admin.instructors*') ? 'on' : '' }}">Instructors</a>
    @endif
    @if (auth()->user()->allows('field.dispatch'))
    <a href="{{ route('admin.dispatch') }}" class="{{ request()->routeIs('admin.dispatch*') ? 'on' : '' }}">Dispatch</a>
    <a href="{{ route('admin.locations') }}" class="{{ request()->routeIs('admin.locations*') ? 'on' : '' }}">Locations</a>
    @endif
    @if (auth()->user()->allows('field.enrollments'))
    <a href="{{ route('admin.practicals') }}" class="{{ request()->routeIs('admin.practicals*') ? 'on' : '' }}">Practical enrollments</a>
    @endif
    @if (auth()->user()->allows('field.clients'))
    <a href="{{ route('admin.clients') }}" class="{{ request()->routeIs('admin.clients*') ? 'on' : '' }}">Clients</a>
    @endif
    @else
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['dashboard'][1]))
    <a href="{{ route('admin.dashboard') }}" class="{{ request()->routeIs('admin.dashboard') ? 'on' : '' }}">Overview</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['reports'][1]))
    <a href="{{ route('admin.reports') }}" class="{{ request()->routeIs('admin.reports*', 'admin.exports') ? 'on' : '' }}">Reports</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['oversight'][1]))
    <a href="{{ route('admin.oversight') }}" class="{{ request()->routeIs('admin.oversight') ? 'on' : '' }}">Oversight</a>
    @endif
    <div class="navsep"></div>
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['schools'][1]))
    <a href="{{ route('admin.schools') }}" class="{{ request()->routeIs('admin.schools*') ? 'on' : '' }}">Schools</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['consoles'][1]))
    <a href="{{ route('admin.consoles') }}" class="{{ request()->routeIs('admin.consoles*') ? 'on' : '' }}">Consoles</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['satellites'][1]))
    <a href="{{ route('admin.satellites') }}" class="{{ request()->routeIs('admin.satellites') ? 'on' : '' }}">Satellites</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['enrollments'][1]))
    <a href="{{ route('admin.enrollments') }}" class="{{ request()->routeIs('admin.enrollments') ? 'on' : '' }}">Enrollments</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['invitations'][1]))
    <a href="{{ route('admin.invitations') }}" class="{{ request()->routeIs('admin.invitations') ? 'on' : '' }}">Invitations &amp; groups</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['companies'][1]))
    <a href="{{ route('admin.companies') }}" class="{{ request()->routeIs('admin.companies') ? 'on' : '' }}">Company codes</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['hubs'][1]))
    <a href="{{ route('admin.hubs') }}" class="{{ request()->routeIs('admin.hubs') ? 'on' : '' }}">Range hubs</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['reviews'][1]))
    <a href="{{ route('admin.reviews') }}" class="{{ request()->routeIs('admin.reviews') ? 'on' : '' }}">Reports to review</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['order-reviews'][1]))
    @php($heldLines = \App\Models\OrderReview::where('status', 'open')->count())
    <a href="{{ route('admin.order-reviews') }}" class="{{ request()->routeIs('admin.order-reviews*') ? 'on' : '' }}">Order reviews{!! $heldLines ? ' <span class="pill bad">'.$heldLines.'</span>' : '' !!}</a>
    @endif
    @php($alertsToAnswer = \App\Models\Alert::where('status', 'open')->whereNotNull('level')->whereNull('answered_at')->count())
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['alerts'][1]))
    <a href="{{ route('admin.alerts') }}" class="{{ request()->routeIs('admin.alerts*') ? 'on' : '' }}">Alerts{!! $alertsToAnswer ? ' <span class="pill bad">'.$alertsToAnswer.'</span>' : '' !!}</a>
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['people'][1]))
    <a href="{{ route('admin.people') }}" class="{{ request()->routeIs('admin.people*') ? 'on' : '' }}">Students</a>
    @endif
    @endif
    @if (auth()->user()->allows(\App\Http\Middleware\AdminLevel::PAGES['audit'][1]))
    <a href="{{ route('admin.audit') }}" class="{{ request()->routeIs('admin.audit') ? 'on' : '' }}">Audit log</a>
    @endif
    @if (auth()->user()->allows('sun.levels'))
    <a href="{{ route('admin.levels') }}" class="{{ request()->routeIs('admin.levels') ? 'on' : '' }}">Levels</a>
    @endif
    <a href="{{ route('admin.password') }}" class="{{ request()->routeIs('admin.password') ? 'on' : '' }}">My password</a>
    <form method="post" action="{{ route('admin.logout') }}">@csrf<button class="ghost" style="color:var(--nav-text)">Sign out</button></form>
    <p class="muted" style="font-size:12px;margin:12px 8px">{{ auth()->user()->email }}@if ($lvl = auth()->user()->levelModel())<br><span class="pill" style="color:var(--nav-text);margin-top:4px">{{ $lvl->code }} · {{ $lvl->name }}{{ $lvl->read_only ? ' · read-only' : '' }}</span>@endif</p>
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
