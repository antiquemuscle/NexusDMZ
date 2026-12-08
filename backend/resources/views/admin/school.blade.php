@extends('admin.layout')
@section('title', $school->name)
@section('content')
<p><a href="{{ route('admin.schools') }}">← Schools</a></p>
<h1>{{ $school->name }} <span class="pill {{ $school->status === 'active' ? 'ok' : 'bad' }}">{{ $school->status }}</span></h1>
<p class="muted">School ID <span class="mono">{{ $school->uid }}</span> · last event {{ $school->last_event_at?->diffForHumans() ?? 'never' }}</p>

@if (session('new_key'))
  <div class="flash key">
    <strong>New key: copy the secret now. It is never shown again.</strong><br>
    Put both in NexusLMS → School Settings → DMZ.<br>
    Key ID <span class="secret">{{ session('new_key')['key_id'] }}</span><br>
    Secret <span class="secret">{{ session('new_key')['secret'] }}</span>
  </div>
@endif

<div class="stats">
  <div><b>{{ $counts['students'] }}</b>students</div>
  <div><b>{{ $counts['events'] }}</b>events</div>
  <div><b>{{ $counts['waiting'] }}</b>waiting</div>
  <div><b>{{ $counts['errors'] }}</b>not placed</div>
</div>

<h2>Keys</h2>
<div class="card">
  <p class="muted">A school can hold two live keys: issue a new one, put it in NexusLMS, then revoke the old one.</p>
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
            @unless ($ro)<form method="post" action="/admin/schools/{{ $school->id }}/keys/{{ $k->id }}/revoke" onsubmit="return confirm('Revoke {{ $k->key_id }}? Requests signed with it will be refused.')">@csrf<button class="danger">Revoke</button></form>@endunless
          @endif
        </td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted">No keys yet.</td></tr>
    @endforelse
  </table>
  @unless ($ro)<form method="post" action="/admin/schools/{{ $school->id }}/keys" class="row" style="margin-top:12px">@csrf
    <label>Label (optional)<input name="label" placeholder="e.g. server4 production"></label>
    <button>Issue a key</button>
  </form>@endunless
</div>

<h2>Status</h2>
<div class="card">
  @unless ($ro)<form method="post" action="/admin/schools/{{ $school->id }}/status">@csrf
    @if ($school->status === 'active')
      <input type="hidden" name="status" value="suspended"><button class="ghost">Suspend (refuse its requests)</button>
    @else
      <input type="hidden" name="status" value="active"><button>Allow it to send again</button>
    @endif
  </form>@endunless
</div>

<h2>Latest events</h2>
<div class="card">
  <table>
    <tr><th>Received</th><th>Type</th><th>Happened</th><th>Student</th><th>Placed</th></tr>
    @forelse ($events as $e)
      <tr>
        <td class="muted">{{ $e->created_at->diffForHumans() }}</td>
        <td class="mono">{{ $e->type }}</td>
        <td class="muted">{{ \Illuminate\Support\Carbon::parse($e->occurred_at)->toDayDateTimeString() }}</td>
        <td class="mono">@if ($e->dmz_id)<a href="{{ route('admin.people.show', $e->dmz_id) }}">{{ $e->dmz_id }}</a>@endif</td>
        <td>@if ($e->projection_error)<span class="pill bad">{{ $e->projection_error }}</span>@elseif ($e->projected_at)<span class="pill ok">yes</span>@else<span class="pill warn">waiting</span>@endif</td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted">Nothing received yet.</td></tr>
    @endforelse
  </table>
</div>
@endsection
