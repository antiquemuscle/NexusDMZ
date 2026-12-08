@extends('admin.layout')
@section('title', 'Schools')
@section('content')
<h1>Schools</h1>
<div class="card">
  <table>
    <tr><th>School</th><th>School ID</th><th>Status</th><th>Live keys</th><th>Students</th><th>Last event</th></tr>
    @forelse ($schools as $s)
      <tr>
        <td><a href="{{ route('admin.schools.show', $s) }}">{{ $s->name }}</a></td>
        <td class="mono">{{ $s->uid }}</td>
        <td><span class="pill {{ $s->status === 'active' ? 'ok' : 'bad' }}">{{ $s->status }}</span></td>
        <td>{{ $s->live_keys }}</td>
        <td>{{ $s->students_count }}</td>
        <td class="muted">{{ $s->last_event_at?->diffForHumans() ?? 'never' }}</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted">No schools yet.</td></tr>
    @endforelse
  </table>
</div>
@unless ($ro)
<h2>Connect a school</h2>
<div class="card">
  <p class="muted">The school ID is on NexusLMS → School Settings, at the top.</p>
  <form method="post" action="/admin/schools" class="row">@csrf
    <label>School ID<input name="uid" value="{{ old('uid') }}" size="30" required></label>
    <label>Name<input name="name" value="{{ old('name') }}" required></label>
    <button>Connect</button>
  </form>
</div>
@endunless
@endsection
