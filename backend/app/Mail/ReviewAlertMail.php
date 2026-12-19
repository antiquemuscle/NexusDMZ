<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Order lines that went to review (user, 2026-12-19; off unless dmz:review-alerts names addresses). */
class ReviewAlertMail extends Mailable
{
    /** @param list<array{school: ?string, course: ?string, email: ?string, reason: string}> $lines */
    public function __construct(public string $orderId, public ?string $sentFrom, public array $lines) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '['.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'NexusDMZ')."] Order {$this->orderId}: ".count($this->lines).' line(s) for review');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.review-alert');
    }
}
