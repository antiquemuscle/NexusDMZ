@extends('field.layout')
@section('title', 'Sign in')
@section('content')
<div class="card field-form" style="max-width:400px;margin:6vh auto">
  <h1>Sign in</h1>
  <form method="post" action="/instructor/login">@csrf
    <p><label>Email<br><input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus></label></p>
    <p><label>Password<br><input type="password" name="password" autocomplete="current-password" required></label></p>
    <p><label>Code from your authenticator app<br><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required></label></p>
    <button>Sign in</button>
  </form>
  <p class="muted" style="margin-top:14px;font-size:13px">No account, or lost your phone? Operations gives you a setup link.</p>
</div>
@endsection
