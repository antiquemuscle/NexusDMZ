@extends('admin.layout')
@section('title', 'Alert '.$alert->uid)
@section('content')
<p><a href="{{ route('admin.alerts') }}">← Alerts</a></p>
<h1>{{ $alert->kindLabel() }}: {{ $alert->subject_name }}</h1>
@if (session('status'))<p class="pill ok">{{ session('status') }}</p>@endif
<div class="card">
  <p>Offline since {{ $alert->offline_since->toDayDateTimeString() }} UTC ({{ $alert->offline_since->diffForHumans() }}).
     Waiting: {{ collect($alert->backlog ?? [])->map(fn ($n, $k) => "$n $k")->implode(', ') ?: 'nothing' }}.
     Status: <strong>{{ $alert->status === 'archived' ? 'cleared and archived' : ($alert->level ?? 'watching') }}</strong>.</p>
  @if ($alert->last_error)<p class="muted">Last error: {{ \Illuminate\Support\Str::limit($alert->last_error, 300) }}</p>@endif
</div>
<h2>Messages</h2>
<div class="card">
  @forelse ($alert->messages as $m)
    <div style="border-bottom:1px solid #eee;padding:8px 0">
      <strong>{{ ucfirst($m->type) }}</strong> <span class="muted">· {{ $m->by }} · {{ $m->at->toDayDateTimeString() }} UTC @if ($m->emailed_to) · emailed to {{ count($m->emailed_to) }} @endif</span>
      <div style="white-space:pre-wrap">{{ $m->body }}</div>
    </div>
  @empty
    <p class="muted">No messages yet: under {{ \App\Services\BacklogAlerts::WARN_DAYS }} days.</p>
  @endforelse
</div>
@if ($alert->status === 'open' && auth()->user()->allows('sun.alerts.change'))
<h2>Answer</h2>
<form method="post" action="{{ route('admin.alerts.show', $alert->uid) }}" class="card">
  @csrf
  <textarea name="answer" rows="4" style="width:100%" placeholder="What is being done about it (required)">{{ old('answer') }}</textarea>
  @error('answer')<p class="pill bad">{{ $message }}</p>@enderror
  <p><button type="submit">Save answer</button> <span class="muted">An answer stops the reminders at this level; a critical alert needs its own answer.</span></p>
</form>
@endif
@endsection
