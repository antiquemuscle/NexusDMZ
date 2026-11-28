@extends('admin.layout')
@section('title', $person->name())
@section('content')
<p><a href="{{ route('admin.people') }}">← People</a></p>
<h1>{{ $person->name() }}</h1>
<p class="muted">DMZ ID <span class="mono">{{ $person->dmz_id }}</span> · since {{ $person->created_at->toFormattedDateString() }} · {{ $answers }} answers</p>

<h2>Logins</h2>
<div class="card"><table>
  <tr><th>School</th><th>NexusLMS user</th><th>Matched as</th><th>Possible duplicate</th></tr>
  @foreach ($person->schoolStudents as $s)
    <tr>
      <td>{{ $s->school->name }}</td><td class="mono">{{ $s->lms_user_id }}</td><td>{{ $s->match }}</td>
      <td>@if ($s->possible_duplicate_at)<span class="pill {{ $s->duplicate_resolution ? 'ok' : 'warn' }}">{{ $s->duplicate_resolution ?? 'open since '.$s->possible_duplicate_at->toFormattedDateString() }}</span>@else — @endif</td>
    </tr>
  @endforeach
</table></div>

<h2>Contacts</h2>
<div class="card">@foreach ($person->contacts as $c)<div><span class="muted">{{ $c->kind }}</span> <span class="mono">{{ $c->value }}</span></div>@endforeach</div>

<h2>Enrollments</h2>
<div class="card"><table>
  <tr><th>Course</th><th>Status</th><th>Company</th><th>Enrolled</th><th>Score</th></tr>
  @forelse ($enrollments as $e)
    <tr><td>{{ $e->course_title ?? $e->course_code ?? 'course '.$e->lms_course_id }}</td><td>{{ $e->status }}</td><td>{{ $e->company_id ?? 'independent' }}</td><td class="muted">{{ $e->enrolled_at ? \Illuminate\Support\Carbon::parse($e->enrolled_at)->toFormattedDateString() : '' }}</td><td>{{ $e->final_score }}</td></tr>
  @empty
    <tr><td colspan="5" class="muted">None.</td></tr>
  @endforelse
</table></div>

<h2>Purge</h2>
<div class="card" style="border-color:var(--bad)">
  <p>Removes this person and everything the DMZ holds about them, for example after a privacy request. NexusLMS is not touched. This can’t be undone.</p>
  <form method="post" action="/admin/people/{{ $person->dmz_id }}/purge" class="row">@csrf
    <label>Reason (kept in the audit log)<input name="reason" size="40" required minlength="5"></label>
    <label>Type the DMZ ID to confirm<input name="confirm" size="32" required></label>
    <button class="danger">Purge</button>
  </form>
</div>
@endsection
