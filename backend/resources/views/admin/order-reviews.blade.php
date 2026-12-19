@extends('admin.layout')
@section('title', 'Order reviews')
@section('content')
<h1>Order reviews</h1>
<p class="muted">Order lines held at this DMZ (2026-12-19): a value the DMZ could not put right, a course, school, company or invitation it can't use, or a line the school refused. Every line either goes on or waits here. Correct and resubmit it, or reject it with a reason. Command Center sees the same reviews through its console; the platform sending the same student and course again closes one on its own. Sensitive values are never shown.</p>

<div class="card">
  <p>
    Show:
    @foreach (['open' => "Open ({$open})", 'closed' => 'Closed'] as $value => $label)
      @if ($status === $value) <strong>{{ $label }}</strong> @else <a href="?status={{ $value }}">{{ $label }}</a> @endif
      @if (! $loop->last) · @endif
    @endforeach
  </p>
  <table>
    <tr><th>Received</th><th>Order</th><th>School</th><th>Student</th><th>Problems</th><th>Status</th></tr>
    @forelse ($reviews as $o)
      <tr>
        <td class="muted">{{ $o->request?->created_at?->diffForHumans() }}<br><a href="{{ route('admin.order-reviews.show', $o->uid) }}"><code>{{ $o->uid }}</code></a></td>
        <td>{{ $o->order_id }}<br><span class="muted">{{ $o->platform?->name }} · {{ $o->stage === 'school' ? 'refused at the school' : 'held at intake' }}</span></td>
        <td>{{ $o->school?->name ?? 'Unknown school' }}</td>
        <td>{{ trim(($o->line['first_name'] ?? '').' '.($o->line['last_name'] ?? '')) }}<br><span class="muted">{{ $o->email }}</span></td>
        <td>@foreach ($o->problems as $p){{ $p['message'] ?? $p['code'] }}<br>@endforeach</td>
        <td><span class="pill {{ $o->isOpen() ? 'bad' : 'ok' }}">{{ $o->status }}</span>@if ($o->resolved_by)<br><span class="muted">{{ $o->resolved_by }}</span>@endif</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted">Nothing here.</td></tr>
    @endforelse
  </table>
  {{ $reviews->links() }}
</div>
@endsection
