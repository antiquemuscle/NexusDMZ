<?php

namespace App\Mail;

use App\Models\Alert;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The email copy of a backlog alert message; answered on the DMZ's Alerts page. */
class BacklogAlertMail extends Mailable
{
    public function __construct(public Alert $alert, public string $type, public string $body) {}

    public function envelope(): Envelope
    {
        $prefix = match ($this->type) {
            'critical' => 'CRITICAL',
            'reminder' => $this->alert->level === 'critical' ? 'CRITICAL reminder' : 'Reminder',
            default => 'Alert',
        };

        return new Envelope(subject: '['.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'NexusDMZ')."] {$prefix}: {$this->alert->kindLabel()} — {$this->alert->subject_name}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.backlog-alert');
    }
}
