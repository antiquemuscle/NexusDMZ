@extends('field.layout')
@section('title', 'Home')
@section('content')
<h1>Welcome, {{ $i->name }}</h1>
<div class="card">
  <table>
    <tr><th>Licence</th><td>{{ $i->licence_no ?: '—' }}</td></tr>
    <tr><th>Instructor</th><td>{{ $i->type === 'external' ? 'External (subcontractor)' : 'AeA internal' }}</td></tr>
    <tr><th>Instructor ID</th><td class="mono">{{ $i->uid }}</td></tr>
  </table>
</div>
<div class="card">
  <h2 style="margin-top:0">Your classes and claims</h2>
  <p class="muted">Coming next: classes offered at your locations, your claims, and results waiting to go up.</p>
</div>
@endsection
