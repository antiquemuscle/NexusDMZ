@extends('admin.layout')
@section('title', 'Levels')
@section('content')
@php($lock = ! $onSun || $ro)
<style>
  .dash { display:flex; flex-direction:column; height:calc(100vh - 48px); }
  .dash-bar { position:sticky; top:0; z-index:5; display:flex; align-items:center; gap:6px; padding:10px 0; background:var(--bg); border-bottom:1px solid var(--line); }
  .dash-bar a { color:var(--muted); text-decoration:none; padding:6px 10px; border-radius:6px; } .dash-bar a:hover { background:var(--code); color:var(--text); }
  .dash-bar .grow { flex:1; }
  .dash-body { overflow-y:auto; flex:1; padding:6px 2px 40px; }
  .dash-body section { scroll-margin-top:8px; margin-bottom:28px; }
  .matrix td, .matrix th { text-align:center; } .matrix td:first-child, .matrix th:first-child { text-align:left; }
  .matrix { font-size:13px; } .matrix td, .matrix th { padding:6px 4px; }
  .matrix td:first-child { min-width:190px; max-width:230px; }
  .matrix select { padding:3px 4px; font-size:13px; width:84px; } .matrix select.domain { width:104px; } .matrix input[type=text] { width:104px; padding:4px 6px; font-size:13px; }
  .mode-change { border-color:var(--ok) !important; } .mode-none { color:var(--muted); }
</style>

<form method="post" action="{{ url('/admin/levels') }}" class="dash" id="levels-form">@csrf
  <div class="dash-bar">
    <a href="#levels">Levels</a><a href="#console">Console</a><a href="#admins">Admins</a>@if ($onSun)<a href="#heartbeat">Heartbeat</a>@endif
    <span class="grow"></span>
    @unless ($ro)<button>Save</button>@endunless
  </div>
  <div class="dash-body">
    <h1>Levels</h1>
    <p class="muted">The DMZ admin decides here what each level can see and change. @if ($onSun) Set on the Sun; every satellite gets the levels with the next push. @else These are the Sun's levels: they are changed on the Sun. Admins' levels on this DMZ are set here. @endif Every change is in the audit log.</p>

    <section id="levels">
      <h2>What each level can see and change on the DMZ</h2>
      <div class="card" style="overflow-x:auto">
        <table class="matrix">
          <tr><th></th>@foreach ($levels as $l)<th class="mono">{{ $l->code }}</th>@endforeach</tr>
          @foreach (['name' => 'Name', 'persona' => 'Who', 'scope' => 'Scope'] as $field => $label)
            <tr><td class="muted">{{ $label }}</td>@foreach ($levels as $l)<td>@if ($lock){{ $l->$field }}@else<input type="text" name="levels[{{ $l->code }}][{{ $field }}]" value="{{ old("levels.{$l->code}.{$field}", $l->$field) }}">@endif</td>@endforeach</tr>
          @endforeach
          <tr><td class="muted">Domain</td>@foreach ($levels as $l)<td>@if ($lock){{ \App\Models\Level::DOMAINS[$l->domain] ?? $l->domain }}@else<select class="domain" name="levels[{{ $l->code }}][domain]">@foreach (\App\Models\Level::DOMAINS as $k => $v)<option value="{{ $k }}" @selected($l->domain === $k)>{{ $v }}</option>@endforeach</select>@endif</td>@endforeach</tr>
          @foreach (\App\Models\Level::AREAS as $area => [$label, $changes])
            <tr><td>{{ $label }}</td>@foreach ($levels as $l)
              @php($mode = $l->mode($area))
              <td>@if ($lock)<span class="{{ $mode === 'change' ? 'pill ok' : ($mode === 'see' ? 'pill' : 'muted') }}">{{ ucfirst($mode) }}</span>@else
                <select name="levels[{{ $l->code }}][areas][{{ $area }}]" class="mode-{{ $mode }}">
                  <option value="none" @selected($mode === 'none')>None</option>
                  <option value="see" @selected($mode === 'see')>See</option>
                  @if ($changes)<option value="change" @selected($mode === 'change')>Change</option>@endif
                </select>@endif</td>
            @endforeach</tr>
          @endforeach
          <tr><td class="muted">Read-only</td>@foreach ($levels as $l)<td class="muted">{{ $l->read_only ? 'yes' : '' }}</td>@endforeach</tr>
        </table>
      </div>
    </section>

    <section id="console">
      <h2>What a console user at each level may do</h2>
      <p class="muted">For a LEXaiNOVA console user whose access rule names the level. Masking and step-up unmasking stay in the console.</p>
      <div class="card" style="overflow-x:auto">
        <table class="matrix">
          <tr><th></th>@foreach ($levels as $l)<th class="mono">{{ $l->code }}</th>@endforeach</tr>
          @foreach (\App\Models\Level::CONSOLE as $task => $label)
            <tr><td>{{ $label }}</td>@foreach ($levels as $l)<td><input type="checkbox" name="levels[{{ $l->code }}][console][]" value="{{ $task }}" @checked($l->allows($task)) @disabled($lock)></td>@endforeach</tr>
          @endforeach
        </table>
      </div>
    </section>

    <section id="admins">
      <h2>Admins on this DMZ</h2>
      <div class="card">
        <table>
          <tr><th>Admin</th><th>Email</th><th>Level</th></tr>
          @foreach ($admins as $a)
            <tr><td>{{ $a->name }}</td><td class="mono">{{ $a->email }}</td>
              <td>@if ($a->is(auth()->user()) || $ro){{ $a->level ?? 'none' }}@if ($a->is(auth()->user())) <span class="muted">(you: another admin changes your level)</span>@endif
                @else<select name="admins[{{ $a->id }}]">@foreach ($levels as $l)<option value="{{ $l->code }}" @selected($a->level === $l->code)>{{ $l->code }} · {{ $l->name }}</option>@endforeach</select>@endif</td></tr>
          @endforeach
        </table>
      </div>
    </section>

    @if ($onSun)
    <section id="heartbeat">
      <h2>Heartbeat</h2>
      <p class="muted">The Sun checks every satellite every {{ \App\Services\Relay\Heartbeat::SECONDS }} seconds. How many checks in a row a satellite may miss before an alert, and before a critical alert. A satellite left blank uses these.</p>
      <div class="card">
        <table>
          <tr><th></th><th>Alert after (missed in a row)</th><th>Critical after</th><th class="muted">Now</th></tr>
          <tr><td>Every satellite</td>
            <td><input type="number" min="1" name="warning" value="{{ old('warning', $thresholds['warning']) }}" @disabled($ro)> <span class="muted">= {{ $thresholds['warning'] * 15 }} s</span></td>
            <td><input type="number" min="2" name="critical" value="{{ old('critical', $thresholds['critical']) }}" @disabled($ro)> <span class="muted">= {{ $thresholds['critical'] * 15 }} s</span></td><td></td></tr>
          @foreach ($satellites as $s)
            <tr><td>{{ $s->name }}</td>
              <td><input type="number" min="1" name="satellites[{{ $s->id }}][warning]" value="{{ $s->heartbeat_warning }}" placeholder="{{ $thresholds['warning'] }}" @disabled($ro)></td>
              <td><input type="number" min="2" name="satellites[{{ $s->id }}][critical]" value="{{ $s->heartbeat_critical }}" placeholder="{{ $thresholds['critical'] }}" @disabled($ro)></td>
              <td class="muted">{{ $s->missed_beats ? $s->missed_beats.' missed in a row' : 'answering' }}</td></tr>
          @endforeach
        </table>
      </div>
    </section>
    @endif
  </div>
</form>

@if ($onSun && ! $ro)
<form method="post" action="{{ url('/admin/levels/add') }}" class="card" style="margin-top:10px">@csrf
  <strong>Add a level</strong>
  <input name="code" placeholder="Code, e.g. C-L5" required pattern="[A-Z0-9-]+">
  <input name="name" placeholder="Name" required>
  <select name="domain">@foreach (\App\Models\Level::DOMAINS as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select>
  <button class="ghost">Add</button>
</form>
@endif
@endsection
