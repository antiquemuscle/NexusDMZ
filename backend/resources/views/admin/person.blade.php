@extends('admin.layout')
@section('title', $person->name())
@section('content')
<p><a href="{{ route('admin.people') }}">← Students</a></p>
<h1>{{ $person->name() }}</h1>
<p class="muted" style="margin-top:-8px">DMZ ID <span class="mono">{{ $person->dmz_id }}</span> · in the DMZ since {{ $person->created_at->toFormattedDateString() }} · {{ $person->schoolStudents->count() }} {{ $person->schoolStudents->count() === 1 ? 'school' : 'schools' }} · {{ number_format($answers) }} answers</p>
<div class="secbar">
  <a href="#schools">Schools</a><a href="#enrollments">Enrollments</a><a href="#groups">Groups</a><a href="#permissions">Permissions</a><a href="#activity">Activity</a><a href="#views">Who opened this</a>
  @unless ($ro)<a href="#purge">Purge</a>@endunless
  <span class="end ro-note">Opening this record is recorded.</span>
</div>

<div class="tiles">
  <div class="tile"><div class="l">Enrollments</div><div class="v">{{ $enrollments->count() }}</div></div>
  <div class="tile"><div class="l">Completed</div><div class="v">{{ $enrollments->where('status', 'completed')->count() }}</div></div>
  <div class="tile"><div class="l">In progress</div><div class="v">{{ $enrollments->whereIn('status', ['active', 'in_progress'])->count() }}</div></div>
  <div class="tile"><div class="l">Contacts</div><div class="v">{{ $person->contacts->count() }}</div><div class="d">@foreach ($person->contacts as $c)<span class="mono">{{ $c->value }}</span>@if (! $loop->last)<br>@endif @endforeach</div></div>
</div>

<h2 id="schools">Schools</h2>
<div class="card"><table>
  <tr><th>School</th><th>NexusLMS user</th><th>Matched as</th><th>Registered</th><th>Possible duplicate</th></tr>
  @foreach ($person->schoolStudents as $s)
    <tr>
      <td>{{ $s->school->name }}</td><td class="mono">{{ $s->lms_user_id }}</td><td>{{ $s->match === 'known' ? 'Known person' : 'New person' }}</td>
      <td class="muted">{{ $s->created_at?->toFormattedDateString() }}</td>
      <td>@if ($s->possible_duplicate_at)<span class="pill {{ $s->duplicate_resolution ? 'ok' : 'warn' }}">{{ $s->duplicate_resolution ? str_replace('_', ' ', $s->duplicate_resolution) : '⚠ open since '.$s->possible_duplicate_at->toFormattedDateString() }}</span>@else — @endif</td>
    </tr>
  @endforeach
</table></div>

<h2 id="enrollments">Enrollments</h2>
<div class="card"><table>
  <tr><th>Course</th><th>School</th><th>Company</th><th>Status</th><th class="num">Score</th><th>Enrolled</th><th>Expires</th><th>Answers</th></tr>
  @forelse ($enrollments as $e)
    @php $st = $answerStats[$e->school_id.':'.$e->lms_enrollment_id] ?? collect(); @endphp
    <tr>
      <td>{{ $e->course_title ?? $e->course_code ?? 'course '.$e->lms_course_id }}@if ($e->course_code && $e->course_title)<div class="muted mono">{{ $e->course_code }}</div>@endif</td>
      <td>{{ $e->school?->name }}</td>
      <td>{{ $e->company_id ?? 'independent' }}</td>
      <td><span class="pill {{ $e->status === 'completed' ? 'ok' : (in_array($e->status, ['failed', 'expired'], true) ? 'warn' : '') }}">{{ str_replace('_', ' ', $e->status) }}</span>
        @if (($history[$e->id] ?? collect())->count() > 1)
          <details><summary class="muted" style="font-size:12px;cursor:pointer">History</summary>
            @foreach ($history[$e->id] as $h)<div class="muted" style="font-size:12px">{{ \Illuminate\Support\Carbon::parse($h->at)->toDateString() }} · {{ str_replace('_', ' ', $h->status) }}@if ($h->final_score !== null) · {{ $h->final_score }}@endif</div>@endforeach
          </details>
        @endif
      </td>
      <td class="num">{{ $e->final_score }}</td>
      <td class="muted">{{ $e->enrolled_at?->toDateString() }}</td>
      <td class="muted">{{ $e->expires_at?->toDateString() }}</td>
      <td class="muted" style="font-size:12px">@forelse ($st as $a){{ $a->kind }}: {{ $a->ok }}/{{ $a->n }}@if (! $loop->last)<br>@endif @empty — @endforelse</td>
    </tr>
  @empty
    <tr><td colspan="8" class="muted">None.</td></tr>
  @endforelse
</table></div>

<div class="grid2">
  <div class="card" id="groups">
    <h2 style="margin-top:0">Groups</h2>
    <table>
      <tr><th>Group</th><th>School</th><th>Company</th><th>Joined</th><th>Left</th></tr>
      @forelse ($groups as $g)
        <tr><td>{{ $g->group }}</td><td>{{ $g->school }}</td><td>{{ $g->company ?? $g->company_id ?? 'independent' }}</td><td class="muted">{{ \Illuminate\Support\Carbon::parse($g->joined_at)->toDateString() }}</td><td class="muted">{{ $g->left_at ? \Illuminate\Support\Carbon::parse($g->left_at)->toDateString() : 'current' }}</td></tr>
      @empty
        <tr><td colspan="5" class="muted">In no group.</td></tr>
      @endforelse
    </table>
  </div>
  <div class="card" id="permissions">
    <h2 style="margin-top:0">Company permissions</h2>
    <p class="muted" style="margin-top:0">An independent student's permission for a company to see their training.</p>
    <table>
      @forelse ($permissions as $p)
        <tr><td>{{ $p->company ?? $p->company_id }}</td><td class="muted">granted {{ \Illuminate\Support\Carbon::parse($p->granted_at)->toDateString() }}</td><td>@if ($p->withdrawn_at)<span class="pill warn">withdrawn {{ \Illuminate\Support\Carbon::parse($p->withdrawn_at)->toDateString() }}</span>@else<span class="pill ok">current</span>@endif</td></tr>
      @empty
        <tr><td class="muted">None.</td></tr>
      @endforelse
    </table>
  </div>
</div>

<h2 id="activity">Recent activity</h2>
<div class="card"><table>
  <tr><th>When</th><th>School</th><th>Event</th><th>Applied</th></tr>
  @forelse ($events as $ev)
    <tr><td class="muted">{{ $ev->occurred_at?->format('Y-m-d H:i') }}</td><td>{{ $ev->school?->name }}</td><td class="mono">{{ $ev->type }}</td>
      <td>@if ($ev->projection_error)<span class="pill bad">refused: {{ $ev->projection_error }}</span>@else<span class="pill ok">✓</span>@endif</td></tr>
  @empty
    <tr><td colspan="4" class="muted">No events.</td></tr>
  @endforelse
</table>
<p class="muted" style="margin:8px 0 0">The last 30 changes the schools sent about this student.</p></div>

<h2 id="views">Who opened this record</h2>
<div class="card"><table>
  <tr><th>When</th><th>Who</th></tr>
  @foreach ($views as $v)
    <tr><td class="muted">{{ $v->viewed_at->format('Y-m-d H:i') }}</td><td>{{ $v->actor }}</td></tr>
  @endforeach
</table></div>

@unless ($ro)
<h2 id="purge">Purge</h2>
<div class="card" style="border-color:var(--bad)">
  <p>Removes this person and everything the DMZ holds about them, for example after a privacy request. NexusLMS is not touched. This can’t be undone.</p>
  <form method="post" action="/admin/people/{{ $person->dmz_id }}/purge" class="row">@csrf
    <label>Reason (kept in the audit log)<input name="reason" size="40" required minlength="5"></label>
    <label>Type the DMZ ID to confirm<input name="confirm" size="32" required></label>
    <button class="danger">Purge</button>
  </form>
</div>
@endunless
@endsection
