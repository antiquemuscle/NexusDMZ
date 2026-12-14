@extends('admin.layout')
@section('title', 'Locations')
@section('content')
<h1>Locations</h1>
<p class="muted">The range hubs come from the Sun: each company keeps its own list (its MSA) through its LEXaiNOVA console, and RETAIL is the default list. A student chooses from their company’s hubs, and dispatch only seats them there. A hub the company dropped is no longer used for new classes; classes already claimed there stay. Assign instructors to hubs on the Instructors page; one place approved by two companies is two hubs.</p>
<div class="card">
  <table>
    <tr><th>Hub</th><th>Town</th><th>Company code</th><th>Type</th><th>Address</th><th>Instructors</th><th>Status</th><th></th></tr>
    @forelse ($locations as $l)
      <tr>
        <td>{{ $l->name }}@if (! $l->uid) <span class="muted">(local, before hubs)</span>@endif</td>
        <td>{{ $l->town ?? '' }}</td>
        <td>{{ $l->company_code ?? '—' }}</td>
        <td>{{ $l->kind ? ucfirst($l->kind) : '—' }}</td>
        <td>{{ $l->address ?? '' }}</td>
        <td class="num">{{ $l->instructors_count }}</td>
        <td><span class="pill {{ $l->active ? 'ok' : '' }}">{{ $l->active ? 'in use' : ($l->uid ? 'dropped' : 'retired') }}</span></td>
        <td>@if (! $ro && ! $l->uid)<form method="post" action="{{ route('admin.locations.update', $l) }}">@csrf<input type="hidden" name="active" value="{{ $l->active ? 0 : 1 }}"><button class="ghost">{{ $l->active ? 'Retire' : 'Use again' }}</button></form>@endif</td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted">No hubs yet. They arrive from the Sun once a company’s list is kept.</td></tr>
    @endforelse
  </table>
</div>
@endsection
