@extends('admin.layout')
@section('title', 'Enrollments')
@section('content')
<h1>Enrollments</h1>
<p class="muted">Enrollment platforms send orders to a satellite with their key. The Sun collects them on its push, splits them per school, and each school fetches its share on its cycle and answers line by line. Sensitive values are never shown here, and are deleted once the next stop has them.</p>

<h2>Platforms on this DMZ</h2>
<div class="card">
  <table>
    <tr><th>Platform</th><th>Status</th><th>May enroll into</th><th>Live keys</th><th>Key last used</th></tr>
    @forelse ($platforms as $row)
      @php($p = $row['platform'])
      <tr>
        <td>{{ $p->name }}</td>
        <td><span class="pill {{ $p->status === 'active' ? 'ok' : 'bad' }}">{{ $p->status }}</span></td>
        <td>{{ $row['schools'] }}</td>
        <td>{{ $p->live_keys }}</td>
        <td class="muted">{{ $row['last_used'] ? \Illuminate\Support\Carbon::parse($row['last_used'])->diffForHumans() : 'never' }}</td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted">No platforms. Add one with <code>dmz:platform:add</code>.</td></tr>
    @endforelse
  </table>
</div>

<h2>Requests received here (latest 100)</h2>
<div class="card">
  <table>
    <tr><th>Receipt</th><th>Platform</th><th>Order</th><th>Lines</th><th>Status</th><th>Received</th><th>Handed to the Sun</th><th>Finished</th></tr>
    @forelse ($requests as $r)
      @php($shown = \App\Services\Enroll\OrderReviews::overlay($r, $r->results))
      @php($refused = collect($shown)->where('status', 'refused')->count())
      @php($held = collect($shown)->where('status', 'held')->count())
      @php($status = \App\Services\Enroll\OrderReviews::status($r, $shown))
      <tr>
        <td><code>{{ $r->receipt }}</code></td>
        <td>{{ $r->platform?->name }}</td>
        <td>{{ $r->order_id }}<br><span class="muted">{{ $r->source }}</span></td>
        <td>{{ count($r->lines) }}@if ($refused) <span class="muted">({{ $refused }} refused)</span>@endif @if ($held) <span class="muted">({{ $held }} held for review)</span>@endif</td>
        <td><span class="pill {{ in_array($status, ['completed', 'reviewed'], true) ? 'ok' : (in_array($status, ['refused', 'partial', 'held'], true) ? 'bad' : '') }}">{{ $status }}</span></td>
        <td class="muted">{{ $r->created_at->diffForHumans() }}</td>
        <td class="muted">{{ $r->collected_at?->diffForHumans() ?? 'waiting' }}</td>
        <td class="muted">{{ $r->completed_at?->diffForHumans() ?? '' }}</td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted">None yet.</td></tr>
    @endforelse
  </table>
</div>

<h2>Waiting for schools (on the Sun)</h2>
<div class="card">
  <p>{{ $waiting }} {{ $waiting === 1 ? 'item is' : 'items are' }} waiting for a school or its answer.</p>
  <table>
    <tr><th>Item</th><th>School</th><th>From</th><th>Lines</th><th>Status</th><th>Fetched</th><th>Answered</th></tr>
    @forelse ($inbox as $i)
      <tr>
        <td><code>{{ $i->ref }}</code><br><span class="muted">{{ $i->request?->receipt }}</span></td>
        <td>{{ $i->school?->name }}</td>
        <td>{{ $i->payload['platform'] ?? '' }}<br><span class="muted">{{ $i->payload['satellite'] ?? '' }}</span></td>
        <td>{{ count($i->payload['lines'] ?? []) }}</td>
        <td><span class="pill {{ $i->status === 'done' ? 'ok' : '' }}">{{ $i->status === 'at_school' ? 'at the school' : $i->status }}</span></td>
        <td class="muted">{{ $i->fetched_at?->diffForHumans() ?? '' }}</td>
        <td class="muted">{{ $i->done_at?->diffForHumans() ?? '' }}</td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted">None: nothing has come up from a satellite (or this DMZ is not a Sun).</td></tr>
    @endforelse
  </table>
</div>
<p class="muted">Changes are made on the server: <code>dmz:platform:add</code>, <code>dmz:platform:key</code>, <code>dmz:platform:revoke</code>, <code>dmz:platform:status</code> and <code>dmz:platform:list</code> on a satellite.</p>
@endsection
