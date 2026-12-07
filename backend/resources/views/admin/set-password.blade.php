@extends('admin.layout')
@section('title', 'Set your password')
@section('content')
<div class="card" style="max-width:400px;margin:10vh auto">
  <h1>Nexus<span style="color:var(--accent)">DMZ</span> admin</h1>
  @if ($valid)
  <p>Choose a password for <strong>{{ $email }}</strong>. You’ll sign in with this email and password.</p>
  <form method="post" action="/admin/set-password/{{ $token }}">@csrf
    <input type="hidden" name="email" value="{{ $email }}">
    <p><label>New password (12+ characters)<br><input type="password" name="password" required minlength="12" autocomplete="new-password" autofocus style="width:100%"></label></p>
    <p><label>Type it again<br><input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password" style="width:100%"></label></p>
    <button>Set password and sign in</button>
  </form>
  @else
  <p>This link has expired or was already used. Ask a NexusDMZ administrator for a new one, or <a href="/admin/login">sign in</a> if you’ve already set your password.</p>
  @endif
</div>
@endsection
