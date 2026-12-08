@extends('admin.layout')
@section('title', 'Overview')
@section('content')
<h1>Overview</h1>
<div class="secbar">
  <a href="#flow">Data flow</a><a href="#schools">Schools</a><a href="#attention">Needs attention</a><a href="#consoles">Consoles</a><a href="#recent">Recent activity</a>
  <span class="end">@if ($status === 'ok')<span class="pill ok">✓ All clear</span>@else<span class="pill warn">⚠ Needs attention</span>@endif</span>
</div>

<div class="tiles">
  <div class="tile"><div class="l">Schools sending</div><div class="v">{{ number_format($tiles['schools']) }}</div><div class="d">{{ $tiles['suspended'] ? $tiles['suspended'].' suspended' : 'none suspended' }}</div></div>
  <div class="tile"><div class="l">Students</div><div class="v">{{ number_format($tiles['people']) }}</div><div class="d">{{ number_format($tiles['logins']) }} school logins</div></div>
  <div class="tile"><div class="l">Enrollments</div><div class="v">{{ number_format($tiles['enrollments']) }}</div><div class="d">{{ number_format($tiles['completed']) }} completed</div></div>
  <div class="tile"><div class="l">Completed, last 30 days</div><div class="v">{{ number_format($tiles['completed30']) }}</div></div>
  <div class="tile"><div class="l">Answers recorded</div><div class="v">{{ number_format($tiles['answers']) }}</div></div>
  <div class="tile"><div class="l">Consoles</div><div class="v">{{ number_format($tiles['consoles']) }}</div><div class="d">active</div></div>
</div>

<h2 id="flow">Events received per day, last 14 days</h2>
<div class="card">
  @php $max = max(1, $days->max('n')); @endphp
  <div class="bars" role="img" aria-label="Events received per day for the last 14 days, {{ $days->sum('n') }} in all">
    @foreach ($days as $d)
      <div class="b" tabindex="0"><i style="height:{{ $d['n'] ? max(2, round($d['n'] / $max * 100)) : 0 }}%"></i><span class="tip">{{ $d['date']->format('D j M') }}: {{ number_format($d['n']) }} events</span></div>
    @endforeach
  </div>
  <div class="barx">@foreach ($days as $i => $d)<span>{{ $i % 2 === 0 || $loop->last ? $d['date']->format('j M') : '' }}</span>@endforeach</div>
  <p class="muted" style="margin:8px 0 0">{{ number_format($days->sum('n')) }} events in the last 14 days. Each is one change a school sent (a registration, an enrollment, an answer…).</p>
</div>

<h2 id="schools">Schools</h2>
<div class="card"><table>
  <tr><th>School</th><th class="num">Students</th><th class="num">Events, 24 h</th><th class="num">Events, 7 days</th><th>Last event</th><th>Key last used</th><th>Status</th></tr>
  @forelse ($schools as $r)
    <tr>
      <td><a href="{{ route('admin.schools.show', $r['school']) }}">{{ $r['school']->name }}</a></td>
      <td class="num">{{ number_format($r['students']) }}</td>
      <td class="num">{{ number_format($r['day']) }}</td>
      <td class="num">{{ number_format($r['week']) }}</td>
      <td class="muted">{{ $r['school']->last_event_at?->diffForHumans() ?? 'never' }}</td>
      <td class="muted">{{ $r['key_used'] ? \Illuminate\Support\Carbon::parse($r['key_used'])->diffForHumans() : 'never' }}</td>
      <td>@forelse ($r['flags'] as $flag)<span class="pill {{ $flag === 'suspended' ? 'bad' : 'warn' }}">⚠ {{ $flag }}</span> @empty<span class="pill ok">✓ OK</span>@endforelse</td>
    </tr>
  @empty
    <tr><td colspan="7" class="muted">No schools connected yet.</td></tr>
  @endforelse
</table></div>

<h2 id="attention">Needs attention</h2>
<div class="grid2">
  <div class="card">
    <h2 style="margin-top:0">Refused events</h2>
    <p class="muted" style="margin-top:0">Events the DMZ stored but couldn't apply. The school's NexusLMS shows the same reason.</p>
    <table>
      @forelse ($attention['errors'] as $e)
        <tr><td>{{ $e->school?->name }}<div class="muted mono">{{ $e->type }}</div></td><td>{{ $e->projection_error }}<div class="muted">{{ $e->occurred_at?->diffForHumans() }}</div></td></tr>
      @empty
        <tr><td class="flagok">✓ None</td></tr>
      @endforelse
    </table>
  </div>
  <div class="card">
    <h2 style="margin-top:0">Possible duplicates ({{ $attention['duplicate_count'] }} open)</h2>
    <p class="muted" style="margin-top:0">A known person registered from a new login. The school decides whether it's the same person.</p>
    <table>
      @forelse ($attention['duplicates'] as $d)
        <tr><td><a href="{{ route('admin.people.show', $d->person->dmz_id) }}">{{ $d->person->name() }}</a></td><td>{{ $d->school->name }}</td><td class="muted">{{ $d->possible_duplicate_at->diffForHumans() }}</td></tr>
      @empty
        <tr><td class="flagok">✓ None open</td></tr>
      @endforelse
    </table>
  </div>
</div>

<h2 id="consoles">Consoles</h2>
<div class="card"><table>
  <tr><th>Console</th><th>Status</th><th class="num">Active keys</th><th class="num">Scopes</th><th>Last request</th></tr>
  @forelse ($consoles as $c)
    <tr>
      <td><a href="{{ route('admin.consoles.show', $c['console']) }}">{{ $c['console']->name }}</a></td>
      <td><span class="pill {{ $c['console']->status === 'active' ? 'ok' : 'bad' }}">{{ $c['console']->status }}</span></td>
      <td class="num">{{ $c['keys'] }}</td><td class="num">{{ $c['scopes'] }}</td>
      <td class="muted">{{ $c['console']->last_request_at?->diffForHumans() ?? 'never' }}</td>
    </tr>
  @empty
    <tr><td colspan="5" class="muted">No consoles yet.</td></tr>
  @endforelse
</table></div>

<h2 id="recent">Recent activity</h2>
<div class="card"><table>
  <tr><th>When</th><th>Who</th><th>Action</th><th>Subject</th></tr>
  @forelse ($recent as $a)
    <tr><td class="muted">{{ \Illuminate\Support\Carbon::parse($a->created_at)->diffForHumans() }}</td><td>{{ $a->actor }}</td><td class="mono">{{ $a->action }}</td><td>{{ $a->subject }}</td></tr>
  @empty
    <tr><td colspan="4" class="muted">Nothing yet.</td></tr>
  @endforelse
</table>
<p style="margin:10px 0 0"><a href="{{ route('admin.audit') }}">The full audit log →</a></p></div>
@endsection
