@extends('admin.layout')
@section('title', 'Range hubs')
@section('content')
<h1>Range hubs</h1>
<p class="muted">The range hubs each company approved (its MSA), by company code: the first 3 letters of an enrollment’s EAN. A student chooses from the list of their enrollment’s code; a code with no list, and a student with no code, get the RETAIL list. Each company’s LEXaiNOVA console keeps its list in the company’s satellite; changes come up to the Sun, which sends them to NexusLMS and the instructor DMZ. One place approved by two companies is two hubs. When a hub is removed, students who chose it are asked to choose again; classes already set there stay.</p>

@if ($sun)
<p class="muted">On the Sun you can keep any list, and RETAIL is kept only here. A change made here goes down to the company’s satellite like a console’s.</p>
@else
<p class="muted">This satellite is designated to: <strong>{{ $designation ? implode(', ', $designation) : 'no code yet (the Sun sets it)' }}</strong>. The company’s console keeps these lists through the console API; RETAIL comes from the Sun.</p>
@endif
<p><a href="?removed={{ $showRemoved ? 0 : 1 }}">{{ $showRemoved ? 'Hide removed hubs' : 'Show removed hubs' }}</a></p>

@forelse ($hubs as $code => $list)
  <h2>{{ $code === \App\Models\Hub::RETAIL ? 'RETAIL (the default list)' : $code }}
    @if ($sun && $code !== \App\Models\Hub::RETAIL)<span class="muted" style="font-size:13px;font-weight:normal"> · kept by {{ isset($keptBy[$code]) ? implode(', ', $keptBy[$code]) : 'no satellite designated to this code' }}</span>@endif
  </h2>
  <div class="card">
    <table>
      <tr><th>Facility</th><th>Town</th><th>Type</th><th>Address</th><th>MSA</th><th>Kept by</th><th>Status</th>@if ($sun && ! $ro)<th></th>@endif</tr>
      @foreach ($list as $h)
        <tr>
          <td>{{ $h->name }}<div class="muted mono" style="font-size:11px">{{ $h->uid }}</div></td>
          <td>{{ $h->town }}</td>
          <td>{{ ucfirst($h->kind) }}</td>
          <td>{{ $h->address }}</td>
          <td>{{ $h->msa_reference }}</td>
          <td class="muted">{{ $h->console ? "console {$h->console} for ".($h->changed_by ?? $h->created_by) : ($h->changed_by ?? $h->created_by) }}<br>{{ $h->state_at?->diffForHumans() }}</td>
          <td><span class="pill {{ $h->status === 'active' ? 'ok' : '' }}">{{ $h->status === 'active' ? 'on the list' : 'removed' }}</span>@if ($h->status === 'removed')<div class="muted" style="font-size:12px">{{ $h->removed_reason }}</div>@endif</td>
          @if ($sun && ! $ro)
          <td>@if ($h->status === 'active')
            <details><summary>Change</summary>
              <form method="post" action="/admin/hubs/{{ $h->uid }}" style="margin-top:6px">@csrf
                <label>Facility<input name="name" value="{{ $h->name }}" required></label>
                <label>Town<input name="town" value="{{ $h->town }}" required></label>
                <label>Type<select name="kind">@foreach (\App\Models\Hub::KINDS as $k)<option value="{{ $k }}" @selected($h->kind === $k)>{{ ucfirst($k) }}</option>@endforeach</select></label>
                <label>Address<input name="address" value="{{ $h->address }}"></label>
                <label>MSA reference<input name="msa_reference" value="{{ $h->msa_reference }}"></label>
                <label>Note<input name="note" value="{{ $h->note }}"></label>
                <button>Save</button>
              </form>
              <form method="post" action="/admin/hubs/{{ $h->uid }}/remove" class="row" style="margin-top:6px">@csrf<input name="reason" placeholder="Reason" required size="18"><button class="ghost">Remove</button></form>
            </details>
          @endif</td>
          @endif
        </tr>
      @endforeach
    </table>
  </div>
@empty
  <div class="card muted">No hubs yet. They are added once a company’s list is agreed.</div>
@endforelse

@if ($sun && ! $ro)
<h2>Add a hub</h2>
<div class="card">
  <form method="post" action="/admin/hubs" class="row">@csrf
    <label>Company code<input name="company_code" size="8" placeholder="LNS or RETAIL" required value="{{ old('company_code') }}"></label>
    <label>Facility<input name="name" required value="{{ old('name') }}"></label>
    <label>Town<input name="town" required value="{{ old('town') }}"></label>
    <label>Type<select name="kind">@foreach (\App\Models\Hub::KINDS as $k)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ ucfirst($k) }}</option>@endforeach</select></label>
    <label>Address (optional)<input name="address" size="30" value="{{ old('address') }}"></label>
    <label>MSA reference (optional)<input name="msa_reference" value="{{ old('msa_reference') }}"></label>
    <button>Add</button>
  </form>
</div>
@endif
@endsection
