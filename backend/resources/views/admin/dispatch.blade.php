@extends('admin.layout')
@section('title', 'Dispatch')
@section('content')
<h1>Dispatch</h1>
<p class="muted">Students are grouped first by course, preferred date and company code (a class never mixes companies), then placed at the location that fits the most of them (first choice 3 points, any other choice 1). Each group is offered to the instructors at that location; the first to claim it gets the class.</p>
@unless ($ro)
<form method="post" action="{{ route('admin.dispatch.group') }}">@csrf<button>Group waiting students</button> <span class="muted">Replaces the proposed classes not yet claimed; claimed classes are kept.</span></form>
@endunless

<h2>Proposed classes ({{ $proposed->count() }})</h2>
<div class="card">
  <table>
    <tr><th>Date</th><th>Location</th><th>Course</th><th>Students</th><th>Instructors there</th><th></th></tr>
    @forelse ($proposed as $o)
      <tr>
        <td>{{ $o->session_date->format('D j M Y') }}</td>
        <td>{{ $o->location->label() }}</td>
        <td>{{ $o->course_title }}<br><span class="muted">{{ $o->school_name }}</span></td>
        <td>@foreach ($o->students as $s){{ $s->enrollment->studentName() }} <span class="pill {{ $s->fit === 'EXACT_DATE_LOC1' ? 'ok' : ($s->fit === 'EXACT_DATE_BACKUP_LOC' ? '' : 'warn') }}" title="{{ \App\Models\FieldOffer::FITS[$s->fit] }}">{{ $s->fit === 'EXACT_DATE_LOC1' ? '1st choice' : ($s->fit === 'EXACT_DATE_BACKUP_LOC' ? 'other choice' : 'not chosen') }}</span><br>@endforeach</td>
        <td>@if ($o->location->instructors->isEmpty())<span class="pill bad">none assigned</span>@else{{ $o->location->instructors->pluck('name')->implode(', ') }}@endif</td>
        <td>@unless ($ro)<form method="post" action="{{ route('admin.dispatch.cancel', $o) }}">@csrf<button class="ghost">Cancel</button></form>@endunless</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted">None. Group the waiting students to propose classes.</td></tr>
    @endforelse
  </table>
</div>

<h2>Waiting ({{ $waiting->count() }})</h2>
<div class="card">
  <table>
    <tr><th>Code</th><th>Student</th><th>Course</th><th>Preferred date</th><th>Locations, in order</th></tr>
    @forelse ($waiting as $p)
      <tr>
        <td class="mono"><a href="{{ route('admin.practicals.show', $p) }}">{{ $p->code }}</a></td>
        <td>{{ $p->studentName() }}</td>
        <td>{{ $p->course['title'] ?? '' }}</td>
        <td>{{ $p->preferences['preferred_date'] }}@if (! empty($p->preferences['alternate_date']))<br><span class="muted">or {{ $p->preferences['alternate_date'] }}</span>@endif</td>
        <td>
          @foreach ($p->preferences['locations'] ?? [] as $n)
            {{ $n }}
            @if (! in_array(mb_strtolower(trim($n)), $known, true))
              <span class="pill bad" title="Not on the Locations list">unknown</span>
            @endif
            @if (! $loop->last) → @endif
          @endforeach
        </td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted">Nobody is waiting.</td></tr>
    @endforelse
  </table>
</div>

<h2>Claimed classes</h2>
<div class="card">
  <table>
    <tr><th>Date</th><th>Location</th><th>Course</th><th>Students</th><th>Instructor</th><th>Claimed</th></tr>
    @forelse ($claimed as $o)
      <tr><td>{{ $o->session_date->format('D j M Y') }}</td><td>{{ $o->location->label() }}</td><td>{{ $o->course_title }}</td><td class="num">{{ $o->students->count() }}</td>
        <td>{{ $o->instructor?->name }}</td><td class="muted">{{ $o->claimed_at?->diffForHumans() }}</td></tr>
    @empty
      <tr><td colspan="6" class="muted">None yet.</td></tr>
    @endforelse
  </table>
</div>
@endsection
