<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Audit pack · {{ $class->uid }}</title>
<style>
  body { font: 12pt/1.4 system-ui, sans-serif; margin: 24px; color: #111; }
  h1 { font-size: 18pt; margin: 0 0 4px; } h2 { font-size: 13pt; margin: 18px 0 6px; }
  table { border-collapse: collapse; width: 100%; } th, td { border: 1px solid #999; padding: 4px 6px; text-align: left; vertical-align: top; }
  .muted { color: #555; } @media print { .noprint { display: none; } }
</style></head>
<body>
<p class="noprint"><button onclick="window.print()">Print</button></p>
<h1>Practical class record</h1>
<p>{{ $class->label }} · {{ $class->session_date->format('l j F Y') }}@if ($offer) · {{ $offer->location->name }}@endif<br>
Instructor: {{ $i->name }}@if ($i->licence_no) (PSB licence {{ $i->licence_no }}@if ($i->ltc_licence_no), LTC licence {{ $i->ltc_licence_no }}@endif)@elseif ($i->ltc_licence_no) (LTC licence {{ $i->ltc_licence_no }})@endif · session {{ $class->uid }}<br>
<span class="muted">Printed {{ now()->format('j M Y H:i T') }}. Holds no SSN, driver licence, date of birth, contact details or accommodation information.</span></p>

@foreach ($roster as $row)
<h2>{{ $row['p']->studentName() }} · {{ $row['p']->code }}</h2>
<p class="muted">{{ $row['p']->course['title'] ?? '' }} · {{ $row['p']->school_name }}@if ($row['p']->customer_id) · customer {{ $row['p']->customer_id }}@endif</p>
<table>
  <tr><th>Lesson</th><th>Attempt</th><th>Assessed</th><th>Values</th><th>Grade</th><th>Files</th><th>Status</th></tr>
  @foreach ($row['lessons'] as $l)
    @php($r = $l['result'])
    <tr>
      <td>{{ $l['lesson']['title'] }} (v{{ $l['claim']->version }})</td>
      <td>{{ $l['claim']->attempt }}</td>
      <td>{{ $r?->assessed_at?->format('j M Y H:i') ?? '—' }}</td>
      <td>@if ($r)@foreach ($l['lesson']['items'] as $item)@if (array_key_exists($item['key'], $r->values ?? []))<div>{{ $item['label'] }}: {{ is_bool($r->values[$item['key']]) ? ($r->values[$item['key']] ? 'yes' : 'no') : $r->values[$item['key']] }}</div>@endif @endforeach @else — @endif</td>
      <td>{{ $r ? str_replace('_', ' ', $r->grade) : '—' }}@if ($r?->safety_dismissal) (safety dismissal)@endif @if ($r && ! empty($r->mismatches))<div class="muted">mismatch: {{ collect($r->mismatches)->pluck('key')->implode(', ') }}</div>@endif</td>
      <td>@if ($r)@foreach ($r->files as $f)<div>{{ $f->document_type }}: {{ $f->received_at ? 'received' : 'waiting' }} <span class="muted">{{ substr($f->sha256, 0, 12) }}</span></div>@endforeach @endif</td>
      <td>{{ str_replace('_', ' ', $l['state']) }}</td>
    </tr>
  @endforeach
</table>
@endforeach
</body>
</html>
