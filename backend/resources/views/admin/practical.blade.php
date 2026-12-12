@extends('admin.layout')
@section('title', $p->code)
@section('content')
<p><a href="{{ route('admin.practicals') }}">← Practical enrollments</a></p>
<h1>{{ $p->studentName() }} · <span class="mono">{{ $p->code }}</span></h1>
<div class="card">
  <table>
    <tr><th>School</th><td>{{ $p->school_name }} <span class="muted mono">{{ $p->school_uid }}</span></td></tr>
    <tr><th>Course</th><td>{{ $p->course['title'] ?? '' }} <span class="muted">#{{ $p->course['id'] ?? '' }}, enrollment {{ $p->lms_enrollment_id }}</span></td></tr>
    <tr><th>Customer</th><td>{{ $p->customer_id ?: '—' }}</td></tr>
    <tr><th>Email</th><td>{{ $p->student['email'] ?? '—' }}</td></tr>
    <tr><th>Status</th><td>{{ $p->status }}</td></tr>
    <tr><th>When and where</th><td>@if ($p->preferences)Preferred {{ $p->preferences['preferred_date'] ?? '—' }}, alternate {{ $p->preferences['alternate_date'] ?? '—' }}; {{ implode(' → ', $p->preferences['locations'] ?? []) ?: 'no locations' }} <span class="muted">(entered by {{ $p->preferences['entered_by'] }})</span>@else<span class="muted">not chosen yet</span>@endif</td></tr>
    <tr><th>Received</th><td>{{ $p->updated_at }} <span class="muted">(Sun position {{ $p->seq }})</span></td></tr>
  </table>
</div>
@foreach ($p->lessons as $l)
<h2>{{ $l['title'] }} <span class="muted">v{{ $l['version'] }}{{ $l['template'] ? ' · '.$l['template'] : '' }}{{ $l['expected_hours'] !== null ? ' · '.$l['expected_hours'].' h' : '' }}</span></h2>
<div class="card">
  @if (! empty($l['required_documents']))<p class="muted">Documents needed: {{ implode(', ', $l['required_documents']) }}</p>@endif
  <table class="rep">
    <tr><th>Item</th><th>Key</th><th>Kind</th><th>Rule</th><th>Required</th><th>Clients see</th></tr>
    @foreach ($l['items'] as $i)
      <tr><td>{{ $i['label'] }}</td><td class="mono">{{ $i['key'] }}</td><td>{{ $i['kind'] }}</td>
        <td>{{ collect(['max' => 'out of', 'pass_mark' => 'pass at', 'min' => 'at least', 'document_type' => 'type'])->filter(fn ($w, $k) => isset($i[$k]))->map(fn ($w, $k) => $w.' '.$i[$k])->implode(', ') }}</td>
        <td>{{ ! empty($i['required_to_pass']) ? 'Yes' : '' }}</td><td>{{ ! empty($i['client_visible']) ? 'Yes' : '' }}</td></tr>
    @endforeach
  </table>
</div>
@endforeach
@endsection
