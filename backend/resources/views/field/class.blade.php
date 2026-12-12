@extends('field.layout')
@section('title', 'Class')
@section('content')
<p><a href="/instructor">← Home</a></p>
<h1>{{ $class->label ?: 'Class' }}</h1>
<p class="muted">{{ $class->session_date->format('l j F Y') }}@if ($offer) · {{ $offer->location->name }}@endif · session <span class="mono">{{ $class->uid }}</span>
  @if ($class->released_at) · <span class="pill bad">given up</span>@endif</p>
<p class="muted">Download this class on your kiosk with the session ID above. Results are entered on the kiosk.</p>

@foreach ($roster as $row)
<div class="card">
  <strong>{{ $row['p']->studentName() }}</strong> <span class="muted mono">{{ $row['p']->code }}</span>
  <div class="muted">{{ $row['p']->course['title'] ?? '' }} · {{ $row['p']->school_name }}</div>
  <table style="margin-top:8px">
    <tr><th>Lesson</th><th>Attempt</th><th>State</th><th>Grade</th></tr>
    @foreach ($row['lessons'] as $l)
      <tr><td>{{ $l['lesson']['title'] }}</td><td class="num">{{ $l['claim']->attempt }}</td>
        <td><span class="pill {{ in_array($l['state'], ['passed', 'recorded']) ? 'ok' : ($l['state'] === 'to assess' ? '' : 'warn') }}">{{ str_replace('_', ' ', $l['state']) }}</span></td>
        <td>{{ $l['result'] ? str_replace('_', ' ', $l['result']->grade) : '—' }}</td></tr>
    @endforeach
  </table>
</div>
@endforeach

<p><a href="/instructor/classes/{{ $class->uid }}/audit-pack">Audit pack (print)</a></p>

@if (! $class->released_at && $class->session_date->isFuture())
<h2>Give this class up</h2>
<div class="card">
  <form method="post" action="/instructor/classes/{{ $class->uid }}/release">@csrf
    <p class="muted">Lessons without results are released. If the class came from dispatch, it is cancelled and the students are asked to choose again.</p>
    <label><input type="checkbox" name="confirm" value="1"> I am giving this class up</label>
    <p><button class="ghost">Give it up</button></p>
  </form>
</div>
@endif
@endsection
