@extends('admin.layout')
@section('title', 'Oversight')
@section('content')
<h1>Oversight</h1>
<p class="muted" style="margin-top:-8px">For auditors and regulators: everything this DMZ holds, by the school it came from; who can see what; and who has looked at or released what. Nothing here can be changed.</p>
<div class="secbar">
  <a href="#sources">Data by school</a><a href="#access">Who can see what</a><a href="#exports">Exports</a><a href="#views">Record views</a><a href="#purges">Purges</a>
  <span class="end"><a href="{{ route('admin.audit') }}">Audit log →</a></span>
</div>

<h2 id="sources">Data by school</h2>
<div class="card"><table>
  <tr><th>School</th><th>UID</th><th>Status</th><th class="num">Students</th><th class="num">Enrollments</th><th class="num">Completed</th><th class="num">Answers</th><th class="num">Questions</th><th class="num">Events</th></tr>
  @foreach ($bySchool as $r)
    <tr>
      <td>{{ $r['school']->name }}</td><td class="mono">{{ $r['school']->uid }}</td>
      <td><span class="pill {{ $r['school']->status === 'active' ? 'ok' : 'bad' }}">{{ $r['school']->status }}</span></td>
      <td class="num">{{ number_format($r['students']) }}</td><td class="num">{{ number_format($r['enrollments']) }}</td><td class="num">{{ number_format($r['completed']) }}</td>
      <td class="num">{{ number_format($r['answers']) }}</td><td class="num">{{ number_format($r['questions']) }}</td><td class="num">{{ number_format($r['events']) }}</td>
    </tr>
  @endforeach
  <tr><td><b>All schools</b></td><td></td><td></td>
    @foreach (['students', 'enrollments', 'completed', 'answers', 'questions', 'events'] as $k)<td class="num"><b>{{ number_format($bySchool->sum($k)) }}</b></td>@endforeach
  </tr>
</table></div>

<h2 id="access">Who can see what</h2>
<div class="grid2">
  <div class="card">
    <h2 style="margin-top:0">Admin accounts</h2>
    <table>
      <tr><th>Name</th><th>Email</th><th>Role</th><th>Since</th></tr>
      @foreach ($admins as $u)
        <tr><td>{{ $u->name }}</td><td class="mono">{{ $u->email }}</td><td><span class="pill">{{ $u->role === 'auditor' ? 'Auditor (read-only)' : 'Manager' }}</span></td><td class="muted">{{ $u->created_at?->toDateString() }}</td></tr>
      @endforeach
    </table>
  </div>
  <div class="card">
    <h2 style="margin-top:0">Consoles and their scopes</h2>
    <table>
      <tr><th>Console</th><th>Can read</th><th class="num">Keys</th></tr>
      @forelse ($consoles as $c)
        <tr>
          <td>{{ $c->name }} <span class="pill {{ $c->status === 'active' ? 'ok' : 'bad' }}">{{ $c->status }}</span></td>
          <td>
            @forelse ($c->scopes as $sc)
              <div>{{ $sc->school_id ? ($schoolNames[$sc->school_id] ?? 'school '.$sc->school_id) : 'All schools' }} · {{ $sc->company_id ?? 'all companies' }}@if ($sc->see_questions) · question wording @endif</div>
            @empty
              <span class="muted">Nothing (no scope)</span>
            @endforelse
            @if ($c->manages_access)<div class="muted">Manages its own users' access rules</div>@endif
          </td>
          <td class="num">{{ $c->keys->count() }}</td>
        </tr>
      @empty
        <tr><td class="muted">No consoles.</td></tr>
      @endforelse
    </table>
  </div>
</div>

<h2 id="exports">Exports</h2>
<div class="card"><table>
  <tr><th>When</th><th>Who</th><th>Report</th><th class="num">Rows</th><th>SHA-256</th></tr>
  @forelse ($exports as $x)
    <tr><td class="muted">{{ \Illuminate\Support\Carbon::parse($x->created_at)->format('Y-m-d H:i') }}</td><td>{{ $x->actor }}</td><td>{{ $reports[$x->report] ?? $x->report }}</td><td class="num">{{ number_format($x->rows) }}</td><td class="mono">{{ substr($x->sha256, 0, 16) }}…</td></tr>
  @empty
    <tr><td colspan="5" class="muted">Nothing exported yet.</td></tr>
  @endforelse
</table>
<p style="margin:10px 0 0"><a href="{{ route('admin.exports') }}">The full export record →</a></p></div>

<h2 id="views">Student records opened</h2>
<div class="card"><table>
  <tr><th>When</th><th>Who</th><th>Student record</th></tr>
  @forelse ($views as $v)
    <tr><td class="muted">{{ $v->viewed_at->format('Y-m-d H:i') }}</td><td>{{ $v->actor }}</td><td class="mono">{{ $v->dmz_id }}</td></tr>
  @empty
    <tr><td colspan="3" class="muted">No records opened yet.</td></tr>
  @endforelse
</table></div>

<h2 id="purges">Purges</h2>
<div class="card"><table>
  <tr><th>When</th><th>Who</th><th>Person</th><th>Reason</th></tr>
  @forelse ($purges as $p)
    <tr><td class="muted">{{ \Illuminate\Support\Carbon::parse($p->created_at)->format('Y-m-d H:i') }}</td><td>{{ $p->actor }}</td><td class="mono">{{ $p->subject }}</td><td>{{ $p->details['reason'] ?? '' }}</td></tr>
  @empty
    <tr><td colspan="4" class="muted">No purges.</td></tr>
  @endforelse
</table></div>
@endsection
