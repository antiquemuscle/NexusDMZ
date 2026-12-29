@extends('admin.layout')
@section('title', 'Instructors')
@section('content')
<h1>Instructors</h1>
@if ($s = session('setup_link'))
<div class="flash key"><b>Setup link for {{ $s['name'] }}</b> (one use, 7 days). Pass it on privately; it isn’t shown again.<br><span class="secret">{{ $s['link'] }}</span></div>
@endif
<form method="get" class="row" style="margin-bottom:12px"><label>Search<input name="q" value="{{ $q }}" placeholder="Name, email or licence"></label><button class="ghost">Search</button></form>
<div class="card">
  <table>
    <tr><th>Instructor</th><th>PSB licence</th><th>LTC licence</th><th>Type</th><th>Locations</th><th>Status</th><th>Last sign-in</th><th></th></tr>
    @forelse ($instructors as $i)
      <tr>
        <td>{{ $i->name }}<br><span class="muted">{{ $i->email }}</span>@if ($i->source === 'governance')<br><span class="pill">from the Kiosk dashboard</span>@endif</td>
        <td class="mono">{{ $i->licence_no ?: '—' }}</td>
        <td class="mono">{{ $i->ltc_licence_no ?: '—' }}</td>
        <td>{{ $i->type }}</td>
        <td>
          @if ($canDispatch && $locations->isNotEmpty())
          <form method="post" action="{{ route('admin.instructors.locations', $i) }}">@csrf
            @foreach ($locations as $l)<label style="display:block;font-size:13px"><input type="checkbox" name="locations[]" value="{{ $l->id }}" @checked($i->locations->contains($l->id))> {{ $l->label() }}</label>@endforeach
            <button class="ghost" style="margin-top:4px">Save</button>
          </form>
          @else{{ $i->locations->map->label()->implode(', ') ?: '—' }}@endif
        </td>
        <td>
          <span class="pill {{ $i->isActive() ? 'ok' : 'bad' }}">{{ $i->status }}</span>
          @if (! $i->hasAuthenticator())<span class="pill warn">not set up</span>@endif
          @if ($i->isLocked())<span class="pill bad">locked</span>@endif
          @if ($i->lookup_locked_at)<span class="pill bad">lookups locked</span>@endif
        </td>
        <td class="muted">{{ $i->last_signed_in_at?->diffForHumans() ?? 'never' }}</td>
        <td>
          @unless ($ro)
          <form method="post" action="{{ route('admin.instructors.update', $i) }}" class="row">@csrf
            @if ($i->isLocked() || $i->lookup_locked_at)<button name="action" value="unlock" class="ghost">Unlock</button>@endif
            @if ($i->isActive())<button name="action" value="suspend" class="ghost">Suspend</button>@else<button name="action" value="restore" class="ghost">Restore</button>@endif
            <button name="action" value="setup_link" class="ghost" title="Resets their password and authenticator">New setup link</button>
          </form>
          @endunless
        </td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted">No instructors yet.</td></tr>
    @endforelse
  </table>
  {{ $instructors->links() }}
</div>
@unless ($ro)
<h2>Add an instructor</h2>
<div class="card">
  <p class="muted">Every instructor has their own account. They choose their password and set up an authenticator app from the link shown after you add them. Normally accounts come from the Kiosk dashboard in the governance suite; add one here only when that isn’t available.</p>
  <form method="post" action="{{ route('admin.instructors') }}" class="row">@csrf
    <label>Name<input name="name" value="{{ old('name') }}" required></label>
    <label>Email<input type="email" name="email" value="{{ old('email') }}" required></label>
    <label>PSB instructor licence<input name="licence_no" value="{{ old('licence_no') }}"></label>
    <label>LTC instructor licence<input name="ltc_licence_no" value="{{ old('ltc_licence_no') }}"></label>
    <label>Type<select name="type"><option value="internal">AeA internal</option><option value="external" @selected(old('type') === 'external')>External (subcontractor)</option></select></label>
    <button>Add</button>
  </form>
</div>
@endunless
@endsection
