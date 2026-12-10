@extends('admin.layout')
@section('title', 'Reports to review')
@section('content')
<h1>Reports to review</h1>
<p class="muted">Things the DMZ cluster raised for a person to look at: refused enrollment lines, values a school did not save, a field that never changes arriving different, possible duplicate students. Consoles see the ones in their scope (for users allowed reports), add notes and resolve them with a reason; every step is kept. Values themselves are never in a report.</p>

<div class="card">
  <p>
    Show:
    @foreach (['open' => "Open ({$open})", 'resolved' => 'Resolved', 'all' => 'All'] as $value => $label)
      @if ($status === $value) <strong>{{ $label }}</strong> @else <a href="?status={{ $value }}">{{ $label }}</a> @endif
      @if (! $loop->last) · @endif
    @endforeach
  </p>
  <p class="muted">Fields that never change: {{ $neverChange ? implode(', ', $neverChange) : 'none set' }} (set on the Sun with <code>dmz:never-change</code>).</p>
  <table>
    <tr><th>Raised</th><th>Kind</th><th>School</th><th>Student</th><th>What</th><th>Status</th><th>Steps</th></tr>
    @forelse ($reports as $r)
      <tr>
        <td class="muted">{{ $r->created_at->diffForHumans() }}<br><code>{{ $r->uid }}</code></td>
        <td>{{ str_replace('_', ' ', $r->kind) }}</td>
        <td>{{ $r->school?->name ?? '' }}@if ($r->company_id)<br><span class="muted">{{ $r->company_id }}</span>@endif</td>
        <td>@if ($r->dmz_id)<a href="{{ route('admin.people.show', $r->dmz_id) }}"><code>{{ $r->dmz_id }}</code></a>@elseif ($r->details['email'] ?? null){{ $r->details['email'] }}@endif</td>
        <td>{{ $r->summary }}@if ($r->details['key'] ?? null)<br><span class="muted">field: {{ $r->details['key'] }}</span>@endif</td>
        <td><span class="pill {{ $r->status === 'resolved' ? 'ok' : 'bad' }}">{{ $r->status }}</span>@if ($r->resolution)<br><span class="muted">{{ $r->resolution }} ({{ $r->resolved_by }})</span>@endif</td>
        <td class="muted">@foreach ($r->events as $e){{ $e->action }}{{ $e->by ? ' by '.$e->by : '' }}{{ $e->note && $e->action === 'noted' ? ': '.\Illuminate\Support\Str::limit($e->note, 80) : '' }}<br>@endforeach</td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted">Nothing here.</td></tr>
    @endforelse
  </table>
  {{ $reports->links() }}
</div>
@endsection
