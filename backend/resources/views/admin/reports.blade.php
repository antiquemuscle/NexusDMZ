@extends('admin.layout')
@section('title', 'Reports')
@section('content')
<h1>Reports</h1>
<div class="secbar">
  @foreach ($reports as $key => $label)
    <a href="{{ route('admin.reports', ['report' => $key]) }}" @if ($f['report'] === $key) style="font-weight:600;text-decoration:underline" @endif>{{ $label }}</a>
  @endforeach
  <span class="end"><a href="{{ route('admin.exports') }}">Export record →</a></span>
</div>

<form method="get" action="{{ route('admin.reports') }}" class="card row">
  <input type="hidden" name="report" value="{{ $f['report'] }}">
  <label>School
    <select name="school"><option value="">All schools</option>
      @foreach ($schools as $s)<option value="{{ $s->id }}" @selected($f['school'] === $s->id)>{{ $s->name }}</option>@endforeach
    </select>
  </label>
  <label>Company
    <select name="company"><option value="">All</option>
      @if ($f['report'] !== 'students' && $f['report'] !== 'questions')<option value="retail" @selected($f['company'] === 'retail')>Retail (no sponsoring company)</option>@endif
      @foreach ($companies as $c)<option value="{{ $c->company_id }}" @selected($f['company'] === $c->company_id)>{{ $c->name }}</option>@endforeach
    </select>
  </label>
  @if ($f['report'] === 'enrollments')
    <label>Status
      <select name="status"><option value="">Any</option>
        @foreach ($statuses as $st)<option @selected($f['status'] === $st)>{{ $st }}</option>@endforeach
      </select>
    </label>
  @endif
  @if (in_array($f['report'], ['enrollments', 'completions'], true))
    <label>Course<input name="course" value="{{ $f['course'] }}" placeholder="Title or code" size="18"></label>
  @endif
  <label>{{ ['enrollments' => 'Enrolled', 'completions' => 'Completed', 'students' => 'Registered', 'questions' => 'Answered'][$f['report']] }} from<input type="date" name="from" value="{{ $f['from'] }}"></label>
  <label>to<input type="date" name="to" value="{{ $f['to'] }}"></label>
  <button>Show</button>
  <a class="btn" style="background:transparent;color:var(--text);border:1px solid var(--line)" href="{{ route('admin.reports.export', request()->query() + ['report' => $f['report']]) }}">Export CSV</a>
</form>

<div class="card">
  <p class="muted" style="margin-top:0">
    {{ number_format($total) }} {{ $total === 1 ? 'row' : 'rows' }}@if ($total > count($rows)), showing the first {{ count($rows) }}; the export has them all @endif.
    Every export is recorded with its filters, row count and a fingerprint (SHA-256) of the file.
  </p>
  <table class="rep">
    <tr>@foreach ($columns as $c)<th>{{ $c }}</th>@endforeach</tr>
    @forelse ($rows as $r)
      <tr>
        @foreach ($r as $k => $v)
          @if ($k === 'dmz_id')
            <td class="mono"><a href="{{ route('admin.people.show', $v) }}">{{ $v }}</a></td>
          @elseif (is_numeric($v) && ! in_array($k, ['serial', 'lms_user_id'], true))
            <td class="num">{{ $v }}</td>
          @elseif (is_string($v) && preg_match('/^\d{4}-\d\d-\d\d[ T]\d\d:/', $v))
            <td class="muted date">{{ \Illuminate\Support\Carbon::parse($v)->toDateString() }}</td>
          @else
            <td>{{ $v }}</td>
          @endif
        @endforeach
      </tr>
    @empty
      <tr><td colspan="{{ count($columns) }}" class="muted">Nothing matches.</td></tr>
    @endforelse
  </table>
</div>
@endsection
