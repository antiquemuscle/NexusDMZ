@extends('admin.layout')
@section('title', 'Students')
@section('content')
<h1>Students</h1>
<form method="get" class="row card">
  <label>Name, email, phone or DMZ ID<input name="q" value="{{ $q }}" size="40" autofocus></label>
  <button>Search</button>
</form>
@if ($q !== '')
<div class="card">
  <table>
    <tr><th>Name</th><th>DMZ ID</th><th>Logins</th><th>Since</th></tr>
    @forelse ($people as $p)
      <tr>
        <td><a href="{{ route('admin.people.show', $p->dmz_id) }}">{{ $p->name() }}</a></td>
        <td class="mono">{{ $p->dmz_id }}</td>
        <td>{{ $p->school_students_count }}</td>
        <td class="muted">{{ $p->created_at->toFormattedDateString() }}</td>
      </tr>
    @empty
      <tr><td colspan="4" class="muted">No one matches.</td></tr>
    @endforelse
  </table>
</div>
@endif
@endsection
