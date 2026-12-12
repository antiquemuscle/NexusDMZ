@extends('field.layout')
@section('title', 'Set up your authenticator')
@section('content')
<div class="card field-form" style="max-width:440px;margin:6vh auto">
  <h1>Set up your authenticator</h1>
  <p class="muted">Step 2 of 2 · {{ $i->email }}</p>
  <p>Open an authenticator app on your phone (Google Authenticator, Microsoft Authenticator, Authy or similar), add an account, and scan this code.</p>
  <div style="background:#fff;padding:10px;border-radius:8px;width:max-content;margin:0 auto 12px">{!! $qr !!}</div>
  <p class="muted" style="font-size:13px">Can’t scan? Type this key into the app instead:<br><span class="secret">{{ trim(chunk_split($secret, 4, ' ')) }}</span></p>
  <form method="post" action="/instructor/setup/{{ $token }}/authenticator">@csrf
    <p><label>The 6-digit code the app shows<br><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required autofocus></label></p>
    <button>Finish</button>
  </form>
</div>
@endsection
