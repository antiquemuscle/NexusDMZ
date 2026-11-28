<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An action taken in the DMZ itself: admin pages, console commands, purges, keys. */
class AuditEntry extends Model
{
    protected $table = 'audit_log';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public static function record(string $action, ?string $subject = null, array $details = [], ?string $actor = null): self
    {
        $user = auth()->user();

        return self::create([
            'user_id' => $user?->id,
            'actor' => $actor ?? ($user ? $user->email : (app()->runningInConsole() ? 'console command' : null)),
            'action' => $action,
            'subject' => $subject,
            'details' => $details ?: null,
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }
}
