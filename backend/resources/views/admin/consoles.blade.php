@extends('admin.layout')
@section('title', 'Consoles')
@section('content')
<h1>Consoles</h1>
<p class="muted">Management consoles read from this DMZ with the console API. The DMZ never calls them.</p>
<div class="card">
  <table>
    <tr><th>Console</th><th>Status</th><th>Scopes</th><th>Live keys</th><th>Manages access</th><th>Last request</th></tr>
    @forelse ($consoles as $c)
      <tr>
        <td><a href="{{ route('admin.consoles.show', $c) }}">{{ $c->name }}</a></td>
        <td><span class="pill {{ $c->status === 'active' ? 'ok' : 'bad' }}">{{ $c->status }}</span></td>
        <td>{{ $c->scopes_count }}</td>
        <td>{{ $c->live_keys }}</td>
        <td>{{ $c->manages_access ? 'yes' : 'no' }}</td>
        <td class="muted">{{ $c->last_request_at?->diffForHumans() ?? 'never' }}</td>
      </tr>
    @empty
      <tr><td colspan="6" class="muted">No consoles yet.</td></tr>
    @endforelse
  </table>
</div>
@unless ($ro)
<h2>Add a console</h2>
<div class="card">
  <form method="post" action="/admin/consoles" class="row">@csrf
    <label>Name<input name="name" value="{{ old('name') }}" placeholder="e.g. LEXaiNOVA" required></label>
    <label><input type="checkbox" name="manages_access" value="1"> May change who-sees-what for its users</label>
    <button>Add</button>
  </form>
</div>
@endunless
<h2>Who sees what</h2>
<div class="card">
  <p class="muted">Rules set by consoles' admin-level users. A rule applies the same way in every console, inside that console's own scopes.</p>
  <table>
    <tr><th>Console user</th><th>Companies</th><th>Question content</th><th>Changed by</th><th>When</th></tr>
    @forelse ($rules as $r)
      <tr>
        <td>{{ $r->user }}</td>
        <td>{{ $r->companies === null ? 'everything the console has' : (implode(', ', $r->companies) ?: 'none') }}</td>
        <td>{{ $r->see_questions ? 'yes' : 'no' }}</td>
        <td class="muted">{{ $r->updated_by_user }}</td>
        <td class="muted">{{ $r->updated_at->diffForHumans() }}</td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted">No rules yet.</td></tr>
    @endforelse
  </table>
</div>
@endsection
