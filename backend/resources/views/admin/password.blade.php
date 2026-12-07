@extends('admin.layout')
@section('title', 'My password')
@section('content')
<h1>My password</h1>
<div class="card" style="max-width:420px">
  <form method="post" action="/admin/password">@csrf
    <p><label>Current password<br><input type="password" name="current_password" required autocomplete="current-password" style="width:100%"></label></p>
    <p><label>New password (12+ characters)<br><input type="password" name="password" required minlength="12" autocomplete="new-password" style="width:100%"></label></p>
    <p><label>Type it again<br><input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password" style="width:100%"></label></p>
    <button>Change password</button>
  </form>
  <p class="muted" style="margin-bottom:0">Your other sign-ins end when you change it.</p>
</div>
@endsection
