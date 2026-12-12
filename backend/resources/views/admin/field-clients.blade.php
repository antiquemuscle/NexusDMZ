@extends('admin.layout')
@section('title', 'Clients')
@section('content')
<h1>Client keys</h1>
@if ($k = session('new_key'))
<div class="flash key"><b>Key for {{ $k['label'] }}</b>. Copy it now; it isn’t shown again. Keep it on the app’s server or in the device’s secure store.<br><span class="secret">{{ $k['token'] }}</span></div>
@endif
<div class="card">
  <table>
    <tr><th>Key</th><th>Label</th><th>Kind</th><th>Last used</th><th>Status</th><th></th></tr>
    @forelse ($keys as $key)
      <tr>
        <td class="mono">{{ $key->prefix }}…</td>
        <td>{{ $key->label }}</td>
        <td>{{ $key->kind }}</td>
        <td class="muted">{{ $key->last_used_at?->diffForHumans() ?? 'never' }}</td>
        <td><span class="pill {{ $key->revoked_at ? 'bad' : 'ok' }}">{{ $key->revoked_at ? 'revoked' : 'live' }}</span></td>
        <td>@if (! $ro && ! $key->revoked_at)<form method="post" action="{{ route('admin.clients.revoke', $key) }}">@csrf<button class="ghost">Revoke</button></form>@endif</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted">No client keys yet.</td></tr>
    @endforelse
  </table>
</div>
@unless ($ro)
<h2>Issue a key</h2>
<div class="card">
  <form method="post" action="{{ route('admin.clients') }}" class="row">@csrf
    <label>Kind<select name="kind">@foreach ($kinds as $kind => $what)<option value="{{ $kind }}">{{ $kind }}: {{ $what }}</option>@endforeach</select></label>
    <label>Label<input name="label" placeholder="e.g. Luis field portal" required></label>
    <button>Issue</button>
  </form>
</div>
@endunless
@endsection
