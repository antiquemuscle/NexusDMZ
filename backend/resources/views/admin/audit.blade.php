@extends('admin.layout')
@section('title', 'Audit log')
@section('content')
<h1>Audit log</h1>
<div class="card"><table>
  <tr><th>When</th><th>Who</th><th>Action</th><th>Subject</th><th>Details</th></tr>
  @forelse ($entries as $a)
    <tr>
      <td class="muted">{{ $a->created_at->toDayDateTimeString() }}</td>
      <td>{{ $a->actor ?? '—' }}</td>
      <td class="mono">{{ $a->action }}</td>
      <td class="mono">{{ $a->subject }}</td>
      <td class="mono muted">{{ $a->details ? json_encode($a->details) : '' }}</td>
    </tr>
  @empty
    <tr><td colspan="5" class="muted">Nothing yet.</td></tr>
  @endforelse
</table>
{{ $entries->links() }}
</div>
@endsection
