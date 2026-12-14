@extends('admin.layout')
@section('title', 'Sun and satellites')
@section('content')
<h1>Sun and satellites</h1>
<p class="muted">A Sun DMZ takes the schools' data and pushes it on to its satellites, and sends each a heartbeat every 15 seconds. Consoles connect to satellites, never to the Sun. Satellites never call the Sun.</p>

<h2>Satellites this DMZ pushes to</h2>
<div class="card">
  <table>
    <tr><th>Satellite</th><th>Status</th><th>Schools</th><th>Companies</th><th>Company codes</th><th>Pushed every</th><th>Still to send</th><th>Last good push</th><th>Heartbeat</th><th>Last error</th></tr>
    @forelse ($satellites as $row)
      @php($s = $row['satellite'])
      <tr>
        <td>{{ $s->name }}@if ($s->kind === 'instructor') <span class="pill">instructor DMZ</span>@endif<br><span class="muted">{{ $s->url }}</span></td>
        <td><span class="pill {{ $s->status === 'active' && ! $s->last_error ? 'ok' : 'bad' }}">{{ $s->last_error ? 'failing' : $s->status }}</span></td>
        <td>{{ $row['schools'] }}</td>
        <td>{{ $s->company_ids === null ? 'Every company' : implode(', ', $s->company_ids) }}</td>
        <td>@if ($s->kind === 'instructor')<span class="muted">every hub</span>@else{{ $s->company_codes === null ? 'Not designated' : implode(', ', $s->company_codes) }}@endif</td>
        <td>{{ $s->push_seconds }} s</td>
        <td>@if ($s->kind === 'instructor'){{ $row['backlog']['practical'] }} practical enrollments @else{{ $row['backlog']['feed'] }} records, {{ $row['backlog']['questions'] }} question versions @endif</td>
        <td class="muted">{{ $s->last_ok_at?->diffForHumans() ?? 'never' }}</td>
        @php($t = \App\Services\Relay\Heartbeat::thresholdsFor($s))
        <td><span class="pill {{ $s->missed_beats >= $t['warning'] ? 'bad' : ($s->missed_beats > 0 ? 'warn' : 'ok') }}">{{ $s->missed_beats ? $s->missed_beats.' missed in a row' : 'answering' }}</span><br><span class="muted">last {{ $s->heartbeat_at?->diffForHumans() ?? 'never' }} · {{ number_format($s->beats_ok) }} ok, {{ number_format($s->beats_missed) }} missed · alert at {{ $t['warning'] }}, critical at {{ $t['critical'] }}</span></td>
        <td class="muted">{{ $s->last_error ? \Illuminate\Support\Str::limit($s->last_error, 120) : '' }}</td>
      </tr>
    @empty
      <tr><td colspan="10" class="muted">None: this DMZ is not a Sun.</td></tr>
    @endforelse
  </table>
</div>

<h2>Receiving from a Sun</h2>
<div class="card">
  <p>{{ $fromSun }} {{ $fromSun === 1 ? 'school arrives' : 'schools arrive' }} from a Sun.</p>
  <table>
    <tr><th>Sun key</th><th>Label</th><th>Status</th><th>Last used</th></tr>
    @forelse ($sunKeys as $k)
      <tr>
        <td><code>{{ $k->key_id }}</code></td>
        <td>{{ $k->label }}</td>
        <td><span class="pill {{ $k->revoked_at ? 'bad' : 'ok' }}">{{ $k->revoked_at ? 'revoked' : 'live' }}</span></td>
        <td class="muted">{{ $k->last_used_at?->diffForHumans() ?? 'never' }}</td>
      </tr>
    @empty
      <tr><td colspan="4" class="muted">No Sun key: this DMZ is not a satellite.</td></tr>
    @endforelse
  </table>
</div>
<p class="muted">Changes are made on the server: <code>dmz:sun:key:issue</code> on a satellite, then <code>dmz:satellite:add</code>, <code>dmz:satellite:schools</code>, <code>dmz:satellite:status</code>, <code>dmz:satellite:cycle</code>, <code>dmz:satellite:companies</code>, <code>dmz:satellite:codes</code> and <code>dmz:satellite:list</code> on the Sun.</p>
@endsection
