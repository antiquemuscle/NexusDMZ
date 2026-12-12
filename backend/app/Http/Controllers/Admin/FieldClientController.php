<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Models\FieldClientKey;
use App\Models\FieldSession;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Client keys for field apps (instructor API section 2), area field.clients. */
class FieldClientController
{
    public function index()
    {
        return view('admin.field-clients', ['keys' => FieldClientKey::orderByRaw('revoked_at is not null')->latest()->get(), 'kinds' => FieldClientKey::KINDS]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(FieldClientKey::KINDS))], 'label' => ['required', 'string', 'max:120']]);
        [$key, $token] = FieldClientKey::issue($data['kind'], $data['label']);
        AuditEntry::record('field_client_key_issued', "client key {$key->prefix}", ['kind' => $key->kind, 'label' => $key->label]);

        return back()->with('new_key', ['label' => $key->label, 'token' => $token]);
    }

    public function revoke(FieldClientKey $key)
    {
        if (! $key->revoked_at) {
            $key->forceFill(['revoked_at' => now()])->save();
            FieldSession::where('field_client_key_id', $key->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            AuditEntry::record('field_client_key_revoked', "client key {$key->prefix}", ['kind' => $key->kind]);
        }

        return back()->with('status', "Key {$key->prefix} is revoked; anyone signed in through it is signed out.");
    }
}
