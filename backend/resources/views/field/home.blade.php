@extends('field.layout')
@section('title', 'Home')
@section('content')
<h1>Welcome, {{ $i->name }}</h1>
<p class="muted">{{ $i->type === 'external' ? 'External instructor' : 'AeA instructor' }}@if ($i->licence_no) · PSB licence {{ $i->licence_no }}@endif @if ($i->ltc_licence_no) · LTC licence {{ $i->ltc_licence_no }}@endif · your locations: {{ $locations->implode(', ') ?: 'none yet (Operations assigns them)' }}</p>

<h2>Classes offered to you ({{ $offers->count() }})</h2>
@forelse ($offers as $o)
  <div class="card">
    <strong>{{ \Illuminate\Support\Carbon::parse($o['session_date'])->format('D j M Y') }} · {{ $o['location'] }}</strong>
    <div>{{ $o['course']['title'] }} <span class="muted">· {{ $o['school']['name'] }}</span></div>
    <div class="muted" style="margin:6px 0">{{ $o['students_total'] }} {{ $o['students_total'] === 1 ? 'student' : 'students' }}: {{ collect($o['students'])->pluck('name')->implode(', ') }}</div>
    <form method="post" action="/instructor/offers/{{ $o['offer_id'] }}/claim">@csrf<button>Claim this class</button> <span class="muted">The first instructor to claim it gets it.</span></form>
  </div>
@empty
  <div class="card muted">No classes are waiting at your locations.</div>
@endforelse

<h2>Your upcoming classes</h2>
<div class="card">
  <table>
    <tr><th>Date</th><th>Class</th><th>Students</th></tr>
    @forelse ($upcoming as $c)
      <tr><td>{{ $c->session_date->format('D j M Y') }}</td><td><a href="/instructor/classes/{{ $c->uid }}">{{ $c->label ?: 'Class' }}</a></td><td class="num">{{ $c->students_count }}</td></tr>
    @empty
      <tr><td colspan="3" class="muted">None.</td></tr>
    @endforelse
  </table>
</div>

<h2>Lessons waiting for your results ({{ $open->count() }})</h2>
<div class="card">
  <table>
    <tr><th>Student</th><th>Lesson</th><th>Class</th><th>Claim ends</th><th></th></tr>
    @forelse ($open as $c)
      <tr>
        <td>{{ $c->enrollment->studentName() }}</td>
        <td>{{ $c->lesson()['title'] ?? "Lesson {$c->lesson_id}" }}@if ($c->attempt > 1) <span class="pill warn">attempt {{ $c->attempt }}</span>@endif</td>
        <td>@if ($c->fieldClass)<a href="/instructor/classes/{{ $c->fieldClass->uid }}">{{ $c->fieldClass->session_date->format('j M') }}</a>@else<span class="muted">walk-in</span>@endif</td>
        <td class="muted">{{ $c->expires_at->diffForHumans() }}</td>
        <td><form method="post" action="/instructor/claims/{{ $c->uid }}/release">@csrf<button class="ghost">Release</button></form></td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted">None. Results are entered on the kiosk.</td></tr>
    @endforelse
  </table>
</div>

<h2>Results on their way ({{ $waiting->count() }})</h2>
<div class="card">
  <table>
    <tr><th>Student</th><th>Lesson</th><th>Grade</th><th>Status</th></tr>
    @forelse ($waiting as $r)
      <tr>
        <td>{{ $r->claim?->enrollment?->studentName() }}</td>
        <td>{{ $r->claim?->lesson()['title'] ?? "Lesson {$r->lesson_id}" }}@if ($r->kind === 'correction') <span class="pill">correction</span>@endif</td>
        <td>{{ str_replace('_', ' ', $r->grade) }}@if (! empty($r->mismatches)) <span class="pill warn" title="The values don't agree with the grade; NexusLMS will show this">mismatch</span>@endif</td>
        <td>@switch($r->status)
          @case('received')<span class="pill warn">waiting for files</span>@break
          @case('filed')<span class="pill">filed</span>@break
          @case('at_sun')<span class="pill">sent on</span>@break
          @default<span class="pill">{{ str_replace('_', ' ', $r->status) }}</span>
        @endswitch</td>
      </tr>
    @empty
      <tr><td colspan="4" class="muted">None.</td></tr>
    @endforelse
  </table>
</div>

@if ($past->isNotEmpty())
<h2>Past classes</h2>
<div class="card">
  <table>
    <tr><th>Date</th><th>Class</th><th>Students</th><th></th></tr>
    @foreach ($past as $c)
      <tr><td>{{ $c->session_date->format('D j M Y') }}</td><td><a href="/instructor/classes/{{ $c->uid }}">{{ $c->label ?: 'Class' }}</a></td><td class="num">{{ $c->students_count }}</td>
        <td><a href="/instructor/classes/{{ $c->uid }}/audit-pack">Audit pack</a></td></tr>
    @endforeach
  </table>
</div>
@endif
@endsection
