@extends('admin.layout')
@section('title', 'Locations')
@section('content')
<h1>Locations</h1>
<p class="muted">The places practicals are taught. Use the same names as NexusLMS School Settings, so students’ choices match. Assign instructors on the Instructors page.</p>
<div class="card">
  <table>
    <tr><th>Location</th><th>Instructors</th><th>Status</th><th></th></tr>
    @forelse ($locations as $l)
      <tr>
        <td>{{ $l->name }}</td><td class="num">{{ $l->instructors_count }}</td>
        <td><span class="pill {{ $l->active ? 'ok' : '' }}">{{ $l->active ? 'in use' : 'retired' }}</span></td>
        <td>@unless ($ro)<form method="post" action="{{ route('admin.locations.update', $l) }}">@csrf<input type="hidden" name="active" value="{{ $l->active ? 0 : 1 }}"><button class="ghost">{{ $l->active ? 'Retire' : 'Use again' }}</button></form>@endunless</td>
      </tr>
    @empty
      <tr><td colspan="4" class="muted">No locations yet.</td></tr>
    @endforelse
  </table>
</div>
@unless ($ro)
<h2>Add a location</h2>
<div class="card"><form method="post" action="{{ route('admin.locations') }}" class="row">@csrf<label>Name<input name="name" value="{{ old('name') }}" placeholder="e.g. DFW Local" required></label><button>Add</button></form></div>
@endunless
@endsection
