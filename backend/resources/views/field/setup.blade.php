@extends('field.layout')
@section('title', 'Set up your account')
@section('content')
<div class="card field-form" style="max-width:440px;margin:6vh auto">
@if (! $i)
  <h1>This link has expired</h1>
  <p>It was already used, or it is more than 7 days old. Ask Operations for a new one.</p>
@else
  <h1>Set up your account</h1>
  <p class="muted">Step 1 of 2 · {{ $i->name }} · {{ $i->email }}</p>
  <form method="post" action="/instructor/setup/{{ $token }}">@csrf
    <p><label>Choose a password (at least 12 characters)<br><input type="password" name="password" autocomplete="new-password" minlength="12" required autofocus></label></p>
    <p><label>The same password again<br><input type="password" name="password_confirmation" autocomplete="new-password" required></label></p>
    <button>Next: authenticator app</button>
  </form>
@endif
</div>
@endsection
