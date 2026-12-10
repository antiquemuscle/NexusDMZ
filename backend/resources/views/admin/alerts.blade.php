@extends('admin.layout')
@section('title', 'Alerts')
@section('content')
<h1>Alerts</h1>
<p class="muted">A backlog event starts when a connection is down and something is waiting on it. Day {{ \App\Services\BacklogAlerts::WARN_DAYS }}: an alert; day {{ \App\Services\BacklogAlerts::CRITICAL_DAYS }}: a critical alert. Each is emailed to the DMZ managers and reminded daily until someone answers. When the connection is back, reminders stop and the event is archived in the audit log.</p>
<div class="card">
  <p>Show: @if ($archived)<a href="{{ route('admin.alerts') }}">Open</a> · <strong>Archived</strong>@else<strong>Open</strong> · <a href="?show=archived">Archived</a>@endif</p>
  <table>
    <tr><th>Event</th><th>What</th><th>Offline since</th><th>Waiting</th><th>Level</th><th>Answer</th></tr>
    @forelse ($alerts as $a)
      <tr>
        <td><a href="{{ route('admin.alerts.show', $a->uid) }}"><code>{{ $a->uid }}</code></a></td>
        <td>{{ $a->kindLabel() }}<br><span class="muted">{{ $a->subject_name }}</span></td>
        <td class="muted">{{ $a->offline_since->diffForHumans() }}</td>
        <td>{{ collect($a->backlog ?? [])->map(fn ($n, $k) => "$n $k")->implode(', ') }}</td>
        <td>@if ($a->status === 'archived')<span class="pill ok">cleared {{ $a->cleared_at?->diffForHumans() }}</span>@elseif ($a->level)<span class="pill bad">{{ $a->level }}</span>@else<span class="pill">watching (under {{ \App\Services\BacklogAlerts::WARN_DAYS }} days)</span>@endif</td>
        <td>@if ($a->needsAnswer())<strong>Needs an answer</strong>@elseif ($a->answered_by)<span class="muted">{{ $a->answered_by }}</span>@endif</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted">Nothing here.</td></tr>
    @endforelse
  </table>
  {{ $alerts->links() }}
</div>
@endsection
