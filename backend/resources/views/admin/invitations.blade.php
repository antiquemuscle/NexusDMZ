@extends('admin.layout')
@section('title', 'Invitations & groups')
@section('content')
<h1>Invitations &amp; groups</h1>
<p class="muted">A LEXaiNOVA console writes an invitation when it emails a student about an enrollment. It waits here for the student's onboarding, which checks it and sends the order. The Sun keeps every invitation and passes it to each satellite carrying its schools. LEXaiNOVA decides how long an invitation lives and may revoke it. Groups and seats are as NexusLMS counts them, each seat with its own ID; seats an allowed console issued wait as "pending" until NexusLMS applies them. A company link LEXaiNOVA makes stays until it is removed.</p>

<h2>Consoles allowed to write</h2>
<div class="card">
  <p><strong>Invitations:</strong> {{ $consoles->isEmpty() ? 'None.' : $consoles->implode(', ') }} <span class="muted"><code>dmz:console:invites &lt;console&gt;</code></span></p>
  <p><strong>Seats</strong> (issue and revoke): {{ $seatConsoles->isEmpty() ? 'None.' : $seatConsoles->implode(', ') }} <span class="muted"><code>dmz:console:seats &lt;console&gt;</code></span></p>
  <p><strong>Company links:</strong> {{ $linkConsoles->isEmpty() ? 'None.' : $linkConsoles->implode(', ') }} <span class="muted"><code>dmz:console:links &lt;console&gt;</code></span></p>
  <p class="muted">Add <code>--off</code> to stop. Each console then names which of its users may, in their access rule.</p>
</div>

<h2>Invitations (latest 200)</h2>
<div class="card">
  <p>
    @foreach (['' => 'All', 'waiting' => 'Waiting', 'opened' => 'Opened', 'submitted' => 'Submitted', 'enrolled' => 'Enrolled', 'partial' => 'Partial', 'refused' => 'Refused', 'revoked' => 'Revoked', 'expired' => 'Expired', 'locked' => 'Locked'] as $key => $label)
      <a href="{{ route('admin.invitations', $key ? ['status' => $key] : []) }}" class="pill {{ ($status ?? '') === $key ? 'ok' : '' }}">{{ $label }}</a>
    @endforeach
  </p>
  <table>
    <tr><th>Invitation (EAN)</th><th>Company</th><th>Student</th><th>Courses</th><th>Status</th><th>Written</th><th>Opened</th><th>Order</th></tr>
    @forelse ($invitations as $i)
      @php($st = $i->currentStatus())
      <tr>
        <td><code>{{ $i->uid }}</code></td>
        <td>{{ $i->company_id }}</td>
        <td>{{ trim($i->first_name.' '.$i->last_name) }}<br><span class="muted">{{ $i->email }}</span></td>
        <td>{{ count($i->lines) }}</td>
        <td><span class="pill {{ $st === 'enrolled' ? 'ok' : (in_array($st, ['refused', 'revoked', 'expired', 'locked', 'partial'], true) ? 'bad' : '') }}">{{ $st }}</span>
          @if ($i->revoke_reason)<br><span class="muted">{{ $i->revoke_reason }}</span>@endif</td>
        <td class="muted">{{ $i->created_at?->diffForHumans() }}<br>{{ $i->console }} · {{ $i->created_by }}<br>at {{ $i->origin }}</td>
        <td class="muted">{{ $i->opened_at?->diffForHumans() ?? '' }}@if ($i->failed_checks) <br>{{ $i->failed_checks }} failed checks @endif</td>
        <td><code>{{ $i->receipt }}</code></td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted">None yet.</td></tr>
    @endforelse
  </table>
</div>

<h2>NexusLMS groups and seats</h2>
<div class="card">
  <table>
    <tr><th>School</th><th>Group</th><th>Company</th><th>Status</th><th>Seats by course (total / used / left · owed · pending)</th></tr>
    @forelse ($groups as $g)
      <tr>
        <td>{{ $schools[$g->school_id] ?? '' }}</td>
        <td>{{ $g->name }} <span class="muted">#{{ $g->lms_group_id }}{{ $g->sharing ? ' · '.$g->sharing : '' }}</span></td>
        <td>{{ $g->company_id ?? '—' }} <span class="muted">{{ $g->company_id ? ($g->company_source === 'dmz' ? '(linked here)' : '(from NexusLMS)') : '' }}</span></td>
        <td><span class="pill {{ $g->status === 'active' ? 'ok' : 'bad' }}">{{ $g->status }}</span></td>
        <td>
          @forelse ($seats[$g->id] ?? [] as $s)
            {{ $s->course_title ?? 'Course '.$s->lms_course_id }}: {{ $s->total }} / {{ $s->used }} / {{ $s->remaining }}@if ($s->owed) · <span class="pill bad">{{ $s->owed }} owed</span>@endif @if ($p = $pending[$g->school_id.'-'.$g->lms_group_id.'-'.$s->lms_course_id] ?? 0) · {{ $p }} pending @endif<br>
          @empty
            <span class="muted">no seats</span>
          @endforelse
        </td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted">No groups yet. They arrive with NexusLMS's group events. Link one to a company with <code>dmz:group:company &lt;school ID&gt; &lt;group #&gt; &lt;company ID&gt;</code>.</td></tr>
    @endforelse
  </table>
</div>

<h2>Seats changed lately</h2>
<div class="card">
  <table>
    <tr><th>Seat ID</th><th>Group</th><th>Course</th><th>Status</th><th>Issued from</th><th>Reason / refusal</th></tr>
    @forelse ($recentSeats as $seat)
      <tr>
        <td><code>{{ $seat->uid }}</code></td>
        <td>#{{ $seat->lms_group_id }}</td>
        <td>{{ $seat->course_code ?? $seat->lms_course_id }}</td>
        <td><span class="pill {{ in_array($seat->status, ['revoked', 'refused', 'owed'], true) ? 'bad' : 'ok' }}">{{ $seat->status }}</span>{{ $seat->pending_action ? ' · '.$seat->pending_action.' sent' : '' }}</td>
        <td>{{ $seat->issued_from }} <span class="muted">{{ $seat->issued_by }}</span></td>
        <td>{{ $seat->reason ?? $seat->refusal }}</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted">No seats yet. They arrive with NexusLMS's seat events, or are issued from an allowed console.</td></tr>
    @endforelse
  </table>
</div>

<h2>Company links</h2>
<div class="card">
  <table>
    <tr><th>Link</th><th>To</th><th>Company</th><th>Status</th><th>By</th><th>Note / reason</th></tr>
    @forelse ($links as $l)
      <tr>
        <td><code>{{ $l->uid }}</code></td>
        <td>{{ $l->kind === 'group' ? 'Group #'.$l->lms_group_id.' at '.($schools[$l->school_id] ?? '?') : 'Student '.$l->dmz_id }}</td>
        <td>{{ $l->company_id }}</td>
        <td><span class="pill {{ $l->status === 'active' ? 'ok' : 'bad' }}">{{ $l->status }}</span></td>
        <td>{{ $l->created_by }} <span class="muted">{{ $l->console }}</span></td>
        <td>{{ $l->status === 'removed' ? $l->removed_reason : $l->note }}</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted">No company links. LEXaiNOVA makes them from an allowed console, or the DMZ manager with <code>dmz:group:company</code>.</td></tr>
    @endforelse
  </table>
</div>
@endsection
