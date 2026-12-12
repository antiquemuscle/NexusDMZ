@extends('admin.layout')
@section('title', 'Company codes')
@section('content')
<h1>Company codes</h1>
<p class="muted">The first 3 letters of an EAN are its company code: on onboarding orders the order ID is the EAN, so <code>LNS-…</code> carries <code>LNS</code>. Map a code to a company ID here and that company sees every enrollment carrying the code, those that arrived before the mapping too. More than one code can stand for one company. The link is kept at the Sun only: nothing is sent to NexusLMS.</p>

@if ($sun)
<h2>Codes and the companies they stand for</h2>
<div class="card">
  <table>
    <tr><th>Code</th><th>Company ID</th><th>Enrollments</th><th>Note</th><th>Set by</th><th>Changed</th><th></th></tr>
    @forelse ($codes as $c)
      <tr>
        <td class="mono"><a href="?q={{ $c->code }}">{{ $c->code }}</a></td>
        <td class="mono"><a href="?q={{ urlencode($c->company_id) }}">{{ $c->company_id }}</a></td>
        <td>{{ $counts[$c->code] ?? 0 }}</td>
        <td>{{ $c->note }}</td>
        <td class="muted">{{ $c->console ? "console {$c->console} for {$c->set_by}" : $c->set_by }}</td>
        <td class="muted">{{ $c->updated_at?->diffForHumans() }}</td>
        <td>@unless ($ro)<form method="post" action="/admin/companies/{{ $c->code }}/remove" class="row">@csrf<input name="reason" placeholder="Reason" required size="18"><button class="ghost">Remove</button></form>@endunless</td>
      </tr>
    @empty
      <tr><td colspan="7" class="muted">No code is mapped yet.</td></tr>
    @endforelse
  </table>
  @unless ($ro)
  <form method="post" action="/admin/companies" class="row" style="margin-top:12px">@csrf
    <label>Code<input name="code" maxlength="3" size="5" placeholder="LNS" required pattern="[A-Za-z]{3}" value="{{ old('code') }}"></label>
    <label>Company ID<input name="company_id" size="22" required value="{{ old('company_id') }}"></label>
    <label>Note (optional)<input name="note" size="30" value="{{ old('note') }}"></label>
    <button>Map the code</button>
  </form>
  @endunless
</div>

@if ($unmapped->isNotEmpty())
<h2>Codes seen with no company yet</h2>
<div class="card">
  <table>
    <tr><th>Code</th><th>Enrollments</th></tr>
    @foreach ($unmapped as $code)
      <tr><td class="mono"><a href="?q={{ $code }}">{{ $code }}</a></td><td>{{ $counts[$code] }}</td></tr>
    @endforeach
  </table>
</div>
@endif
@else
<div class="card"><p>Company codes are mapped at the Sun. This satellite shows the codes its enrollments carry.</p></div>
@endif

<h2>Find enrollments</h2>
<form method="get" class="row card">
  <label>Company code, company ID or EAN<input name="q" value="{{ $q }}" size="30"></label>
  <button>Search</button>
</form>
@if ($q !== '')
<div class="card">
  <table>
    <tr><th>EAN</th><th>Code</th><th>Company</th><th>School</th><th>Course</th><th>Student</th><th>Status</th><th>Enrolled</th></tr>
    @forelse ($enrollments as $e)
      <tr>
        <td class="mono">{{ $e->ean ?? 'RETAIL' }}</td>
        <td class="mono">{{ $e->company_code }}</td>
        <td class="mono">{{ $e->company_id ?? ($sun && $e->company_code ? ($codes->firstWhere('code', $e->company_code)?->company_id ?? '') : '') }}</td>
        <td>{{ $e->school?->name }}</td>
        <td>{{ $e->course_code ?? $e->lms_course_id }} {{ $e->course_title }}</td>
        <td>@if ($e->person)<a href="{{ route('admin.people.show', $e->person->dmz_id) }}" class="mono">{{ $e->person->dmz_id }}</a>@endif</td>
        <td>{{ $e->status }}</td>
        <td class="muted">{{ $e->enrolled_at?->toFormattedDateString() }}</td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted">No enrollment matches.</td></tr>
    @endforelse
  </table>
  @if ($enrollments->count() === 500)<p class="muted">The first 500 are shown.</p>@endif
</div>
@endif
@endsection
