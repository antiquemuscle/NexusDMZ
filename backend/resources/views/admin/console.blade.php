@extends('admin.layout')
@section('title', $console->name)
@section('content')
<p><a href="{{ route('admin.consoles') }}">← Consoles</a></p>
<h1>{{ $console->name }} <span class="pill {{ $console->status === 'active' ? 'ok' : 'bad' }}">{{ $console->status }}</span></h1>
<p class="muted">Last request {{ $console->last_request_at?->diffForHumans() ?? 'never' }}</p>

@if (session('new_key'))
  <div class="flash key">
    <strong>New key: copy the secret now. It is never shown again.</strong><br>
    Give both to the console's administrator, by a private channel.<br>
    Key ID <span class="secret">{{ session('new_key')['key_id'] }}</span><br>
    Secret <span class="secret">{{ session('new_key')['secret'] }}</span>
  </div>
@endif

<h2>What it may have</h2>
<div class="card">
  <p class="muted">Each scope is a school (or every school) and a company (or every company and every independent student). A company also covers independent students who gave it permission. With no scope, the console sees nothing.</p>
  <table>
    <tr><th>School</th><th>Company</th><th>Question content</th><th></th></tr>
    @forelse ($scopes as $s)
      <tr>
        <td>{{ $s->school?->name ?? 'every school' }}</td>
        <td>{{ $s->company_id ?? 'every company and independent student' }}</td>
        <td>{{ $s->see_questions ? 'yes' : 'no' }}</td>
        <td>@unless ($ro)<form method="post" action="/admin/consoles/{{ $console->id }}/scopes/{{ $s->id }}/remove">@csrf<button class="ghost">Remove</button></form>@endunless</td>
      </tr>
    @empty
      <tr><td colspan="4" class="muted">No scope yet: it sees nothing.</td></tr>
    @endforelse
  </table>
  @unless ($ro)<form method="post" action="/admin/consoles/{{ $console->id }}/scopes" class="row" style="margin-top:12px">@csrf
    <label>School<select name="school_id"><option value="">Every school</option>@foreach ($schools as $school)<option value="{{ $school->id }}">{{ $school->name }}</option>@endforeach</select></label>
    <label>Company<select name="company_id"><option value="">Every company and independent student</option>@foreach ($companies as $company)<option value="{{ $company->company_id }}">{{ $company->name }} ({{ $company->company_id }})</option>@endforeach</select></label>
    <label><input type="checkbox" name="see_questions" value="1"> Question content</label>
    <button>Add scope</button>
  </form>@endunless
</div>

<h2>Keys</h2>
<div class="card">
  <p class="muted">A console can hold two live keys: issue a new one, put it in the console, then revoke the old one.</p>
  <table>
    <tr><th>Key ID</th><th>Label</th><th>Issued</th><th>Last used</th><th></th></tr>
    @forelse ($keys as $k)
      <tr>
        <td class="mono">{{ $k->key_id }}</td>
        <td>{{ $k->label ?? '—' }}</td>
        <td class="muted">{{ $k->created_at->toDayDateTimeString() }}</td>
        <td class="muted">{{ $k->last_used_at?->diffForHumans() ?? 'never' }}</td>
        <td>
          @if ($k->revoked_at)
            <span class="pill bad">revoked {{ $k->revoked_at->toFormattedDateString() }}</span>
          @else
            @unless ($ro)<form method="post" action="/admin/consoles/{{ $console->id }}/keys/{{ $k->id }}/revoke" onsubmit="return confirm('Revoke {{ $k->key_id }}? Requests signed with it will be refused.')">@csrf<button class="danger">Revoke</button></form>@endunless
          @endif
        </td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted">No keys yet.</td></tr>
    @endforelse
  </table>
  @unless ($ro)<form method="post" action="/admin/consoles/{{ $console->id }}/keys" class="row" style="margin-top:12px">@csrf
    <label>Label (optional)<input name="label" placeholder="e.g. LEXaiNOVA production"></label>
    <button>Issue a key</button>
  </form>@endunless
</div>

<h2>Settings</h2>
<div class="card">
  @unless ($ro)<form method="post" action="/admin/consoles/{{ $console->id }}" class="row">@csrf
    <label>Status<select name="status"><option value="active" @selected($console->status === 'active')>active</option><option value="suspended" @selected($console->status === 'suspended')>suspended (refuse its requests)</option></select></label>
    <label><input type="checkbox" name="manages_access" value="1" @checked($console->manages_access)> May change who-sees-what for its users</label>
    <button>Save</button>
  </form>@endunless
</div>
@endsection
