@extends('admin.layout')
@section('title', 'Practical enrollments')
@section('content')
<h1>Practical enrollments</h1>
<p class="muted">Sent by NexusLMS through the Sun. Instructors see one only after looking it up by its code.</p>
<form method="get" class="row" style="margin-bottom:12px"><label>Search<input name="q" value="{{ $q }}" placeholder="Code, last name or course"></label><button class="ghost">Search</button></form>
<div class="card">
  <table>
    <tr><th>Code</th><th>Student</th><th>School</th><th>Course</th><th>Lessons</th><th>When and where</th><th>Status</th><th>Received</th></tr>
    @forelse ($rows as $p)
      <tr>
        <td class="mono"><a href="{{ route('admin.practicals.show', $p) }}">{{ $p->code }}</a></td>
        <td>{{ $p->studentName() }}</td>
        <td>{{ $p->school_name }}</td>
        <td>{{ $p->course['title'] ?? '' }}</td>
        <td class="num">{{ count($p->lessons) }}</td>
        <td>@if ($p->preferences){{ $p->preferences['preferred_date'] ?? '—' }}@if (! empty($p->preferences['locations']))<br><span class="muted">{{ implode(', ', $p->preferences['locations']) }}</span>@endif @else<span class="muted">not chosen</span>@endif</td>
        <td><span class="pill {{ $p->status === 'open' ? 'ok' : '' }}">{{ $p->status }}</span></td>
        <td class="muted">{{ $p->updated_at->diffForHumans() }}</td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted">Nothing received yet.</td></tr>
    @endforelse
  </table>
  {{ $rows->links() }}
</div>
@endsection
