@extends('admin.layout')
@section('title', 'Export record')
@section('content')
<p><a href="{{ route('admin.reports') }}">← Reports</a></p>
<h1>Export record</h1>
<p class="muted">Every report exported from this DMZ: who, when, which report and filters, how many rows, and the file's fingerprint. To prove a file is the one released, compare its SHA-256 with the one here (<span class="mono">sha256sum file.csv</span>).</p>
<div class="card"><table>
  <tr><th>When</th><th>Who</th><th>Report</th><th>Filters</th><th class="num">Rows</th><th>SHA-256</th></tr>
  @forelse ($exports as $x)
    <tr>
      <td class="muted">{{ \Illuminate\Support\Carbon::parse($x->created_at)->format('Y-m-d H:i') }}</td>
      <td>{{ $x->actor }}</td>
      <td>{{ $reports[$x->report] ?? $x->report }}</td>
      <td class="muted">@forelse ($x->filters as $k => $v){{ $k }}: {{ $v }}@if (! $loop->last), @endif @empty all @endforelse</td>
      <td class="num">{{ number_format($x->rows) }}</td>
      <td class="mono" style="word-break:break-all;max-width:260px">{{ $x->sha256 }}</td>
    </tr>
  @empty
    <tr><td colspan="6" class="muted">Nothing exported yet.</td></tr>
  @endforelse
</table></div>
{{ $exports->links() }}
@endsection
