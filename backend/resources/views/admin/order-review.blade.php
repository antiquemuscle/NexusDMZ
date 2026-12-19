@extends('admin.layout')
@section('title', 'Order review')
@section('content')
@php($line = $review->line)
@php($profile = (array) ($line['profile'] ?? []))
@php($keys = (array) ($review->sensitive_keys ?? []))
@php($canChange = auth()->user()->allows('sun.order_reviews.change') && $review->isOpen())
<p><a href="{{ route('admin.order-reviews') }}">← Order reviews</a></p>
<h1>Order {{ $review->order_id }} <span class="pill {{ $review->isOpen() ? 'bad' : 'ok' }}">{{ $review->status }}</span></h1>
<p class="muted">
  <code>{{ $review->uid }}</code> · {{ $review->platform?->name }} · {{ $review->school?->name ?? 'Unknown school' }} ·
  {{ $review->stage === 'school' ? 'refused at the school' : 'held at intake' }} · received {{ $review->request?->created_at?->toDayDateTimeString() }} (receipt <code>{{ $review->request?->receipt }}</code>)
</p>

<div class="card">
  <h2>Problems</h2>
  <ul>@foreach ($review->problems as $p)<li>{{ $p['message'] ?? $p['code'] }}@if ($p['key'] ?? null) <span class="muted">({{ $p['key'] }})</span>@endif</li>@endforeach</ul>
  @if (session('problems'))
    <p><strong>Still wrong, nothing was sent:</strong></p>
    <ul>@foreach (session('problems') as $p)<li>{{ $p['message'] ?? $p['code'] ?? '' }}@if ($p['key'] ?? null) <span class="muted">({{ $p['key'] }})</span>@endif</li>@endforeach</ul>
  @endif
  @if ($review->adjusted)<p class="muted">Reformatted by the DMZ: {{ implode(', ', $review->adjusted) }}</p>@endif
  @unless ($review->isOpen())
    <p><strong>{{ ucfirst($review->status) }}</strong> by {{ $review->resolved_by }}, {{ $review->resolved_at?->toDayDateTimeString() }}: {{ $review->resolution }}@if ($review->new_receipt) (order <code>{{ $review->new_receipt }}</code>)@endif</p>
  @endunless
</div>

<form method="post" action="{{ route('admin.order-reviews.resubmit', $review->uid) }}" class="card" autocomplete="off">
  @csrf
  <h2>The line</h2>
  <table>
    @foreach (['email' => 'Email', 'first_name' => 'First name', 'last_name' => 'Last name', 'phone' => 'Phone', 'state' => 'State', 'type' => 'Type', 'course_id' => 'Course ID', 'course_code' => 'Course code', 'language' => 'Language', 'company_id' => 'Company ID', 'ean' => 'EAN', 'school_id' => 'School ID'] as $k => $label)
      <tr @class(['bad' => in_array($k, $problemKeys, true)])>
        <th>{{ $label }}</th>
        <td><input name="line[{{ $k }}]" value="{{ old("line.$k", is_scalar($line[$k] ?? null) ? $line[$k] : '') }}" @disabled(! $canChange)>@if (in_array($k, $problemKeys, true)) <span class="pill bad">fix</span>@endif</td>
      </tr>
    @endforeach
  </table>

  <h2>Profile</h2>
  <table>
    @foreach ($fields as $f)
      @php($k = $f['key'])
      @php($value = old("profile.$k", $profile[$k] ?? null))
      <tr>
        <th>{{ $f['label'] ?? $k }}@if (! empty($f['required'])) *@endif</th>
        <td>
          @if (! empty($f['sensitive']))
            <input name="profile[{{ $k }}]" value="" autocomplete="off" placeholder="{{ ($keys[$k] ?? null) === 'on_file' ? 'On file; leave blank to keep it' : (($keys[$k] ?? null) === 'reenter' ? 'Needs to be re-entered' : 'Not given') }}" @disabled(! $canChange)>
            @if (($keys[$k] ?? null) === 'reenter') <span class="pill bad">re-enter</span>@elseif (($keys[$k] ?? null) === 'on_file') <span class="pill ok">on file</span>@endif
          @elseif (($f['type'] ?? '') === 'choice')
            <select name="profile[{{ $k }}]" @disabled(! $canChange)>
              <option value="">—</option>
              @if (is_scalar($value) && $value !== '' && ! in_array((string) $value, array_map('strval', (array) $f['options']), true))<option value="{{ $value }}" selected>{{ $value }} (as sent)</option>@endif
              @foreach ((array) $f['options'] as $opt)<option value="{{ $opt }}" @selected((string) $value === (string) $opt)>{{ $opt }}</option>@endforeach
            </select>
          @elseif (($f['type'] ?? '') === 'yes_no' || ! empty($f['acknowledgement']))
            <select name="profile[{{ $k }}]" @disabled(! $canChange)>
              <option value="">—</option>
              <option value="1" @selected($value === true || $value === '1')>Yes</option>
              <option value="0" @selected($value === false || $value === '0')>No</option>
            </select>
          @elseif (($f['type'] ?? '') === 'multi_choice')
            <input name="profile[{{ $k }}]" value="{{ is_array($value) ? implode(', ', $value) : $value }}" @disabled(! $canChange)> <span class="muted">{{ implode(', ', (array) $f['options']) }}</span>
          @else
            <input name="profile[{{ $k }}]" value="{{ is_scalar($value) ? $value : '' }}" @disabled(! $canChange)>@if (($f['type'] ?? '') === 'date') <span class="muted">YYYY-MM-DD</span>@endif
          @endif
          @if (in_array($k, $problemKeys, true)) <span class="pill bad">fix</span>@endif
        </td>
      </tr>
    @endforeach
    @foreach (array_diff_key($profile, $fields->keyBy('key')->all()) as $k => $v)
      <tr class="bad"><th>{{ $k }}</th><td><input name="profile[{{ $k }}]" value="{{ is_scalar($v) ? $v : '' }}" @disabled(! $canChange)> <span class="muted">not a field of this school: clear it to drop it</span></td></tr>
    @endforeach
  </table>
  @if ($canChange)
    <p><label>Note <input name="note" value="{{ old('note') }}" placeholder="What was corrected, and how it was confirmed" size="60"></label></p>
    <p><button type="submit">Resubmit</button> <span class="muted">Checked like any order line; if something is still wrong nothing is sent.</span></p>
  @endif
</form>

@if ($canChange)
<form method="post" action="{{ route('admin.order-reviews.reject', $review->uid) }}" class="card">
  @csrf
  <h2>Reject</h2>
  <p><label>Reason <input name="reason" required size="60" placeholder="Why this line is not enrolled"></label> <button type="submit">Reject</button></p>
</form>
@endif
@endsection
