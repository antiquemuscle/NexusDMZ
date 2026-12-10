@extends('admin.layout')
@section('title', 'Levels')
@section('content')
<h1>Levels</h1>
<p class="muted">Seven tiers, aligned with the LEXaiNOVA consoles' DaVinci roles. A level is a list of tasks: which admin pages its admins use on a DMZ, and what a console user at that level may do. @if ($editable) Set here on the Sun; every satellite gets the change with the next push. @else Set on the Sun; this satellite holds a copy. @endif Every change is in the audit log.</p>

@foreach ($levels as $l)
  <form id="lvl-{{ $l->code }}" method="post" action="{{ url('/admin/levels/'.$l->code) }}">@csrf</form>
@endforeach

<div class="card" style="overflow-x:auto">
  <table>
    <tr><th></th>@foreach ($levels as $l)<th class="mono">{{ $l->code }}</th>@endforeach</tr>
    <tr><td class="muted">Name</td>@foreach ($levels as $l)<td>@if ($editable)<input form="lvl-{{ $l->code }}" name="name" value="{{ $l->name }}" style="width:150px">@else{{ $l->name }}@endif</td>@endforeach</tr>
    <tr><td class="muted">Who</td>@foreach ($levels as $l)<td>@if ($editable)<input form="lvl-{{ $l->code }}" name="persona" value="{{ $l->persona }}" style="width:150px">@else{{ $l->persona }}@endif</td>@endforeach</tr>
    <tr><td class="muted">Domain</td>@foreach ($levels as $l)<td>@if ($editable)<select form="lvl-{{ $l->code }}" name="domain">@foreach (\App\Models\Level::DOMAINS as $k => $v)<option value="{{ $k }}" @selected($l->domain === $k)>{{ $v }}</option>@endforeach</select>@else{{ \App\Models\Level::DOMAINS[$l->domain] ?? $l->domain }}@endif</td>@endforeach</tr>
    <tr><td class="muted">Scope</td>@foreach ($levels as $l)<td>@if ($editable)<input form="lvl-{{ $l->code }}" name="scope" value="{{ $l->scope }}" style="width:150px">@else<span class="muted">{{ $l->scope }}</span>@endif</td>@endforeach</tr>
    <tr><td class="muted">Read-only</td>@foreach ($levels as $l)<td><input type="hidden" form="lvl-{{ $l->code }}" name="read_only" value="0"><input type="checkbox" form="lvl-{{ $l->code }}" name="read_only" value="1" @checked($l->read_only) @disabled(! $editable)></td>@endforeach</tr>
    @php($group = null)
    @foreach (\App\Models\Level::TASKS as $task => [$area, $label])
      @if ($area !== $group)
        @php($group = $area)
        <tr><th colspan="{{ $levels->count() + 1 }}" style="padding-top:14px">{{ $area }}</th></tr>
      @endif
      <tr><td>{{ $label }}</td>@foreach ($levels as $l)<td><input type="checkbox" form="lvl-{{ $l->code }}" name="tasks[]" value="{{ $task }}" @checked($l->allows($task)) @disabled(! $editable)></td>@endforeach</tr>
    @endforeach
    @if ($editable)
      <tr><td></td>@foreach ($levels as $l)<td><button form="lvl-{{ $l->code }}">Save {{ $l->code }}</button></td>@endforeach</tr>
    @endif
  </table>
</div>

@if ($editable)
<h2>Add a level</h2>
<form method="post" action="{{ url('/admin/levels') }}" class="card">@csrf
  <input name="code" placeholder="Code, e.g. C-L5" required pattern="[A-Z0-9-]+">
  <input name="name" placeholder="Name" required>
  <select name="domain">@foreach (\App\Models\Level::DOMAINS as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select>
  <button>Add</button>
</form>
@endif

<h2>Admins on this DMZ</h2>
<div class="card">
  <table>
    <tr><th>Admin</th><th>Email</th><th>Level</th></tr>
    @foreach ($admins as $a)
      <tr><td>{{ $a->name }}</td><td class="mono">{{ $a->email }}</td>
        <td>@if ($a->is(auth()->user())){{ $a->level ?? 'none' }} <span class="muted">(you)</span>@else
          <form method="post" action="{{ url('/admin/levels-admins/'.$a->id) }}" style="display:flex;gap:6px">@csrf
            <select name="level">@foreach ($levels as $l)<option value="{{ $l->code }}" @selected($a->level === $l->code)>{{ $l->code }} · {{ $l->name }}</option>@endforeach</select>
            <button class="ghost">Set</button></form>@endif</td></tr>
    @endforeach
  </table>
</div>
@endsection
