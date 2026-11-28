@extends('admin.layout')
@section('title', 'Sign in')
@section('content')
<div class="card" style="max-width:360px;margin:10vh auto">
  <h1>Nexus<span style="color:var(--accent)">DMZ</span> admin</h1>
  <form method="post" action="/admin/login">@csrf
    <p><label>Email<br><input type="email" name="email" value="{{ old('email') }}" required autofocus style="width:100%"></label></p>
    <p><label>Password<br><input type="password" name="password" required style="width:100%"></label></p>
    <button>Sign in</button>
  </form>
</div>
@endsection
