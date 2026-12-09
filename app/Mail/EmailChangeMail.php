<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** The link that confirms a new sign-in email, sent to that address. */
class EmailChangeMail extends Mailable
{
    use Queueable, SerializesModels;

    /** How long the link works. */
    public const LIFETIME_MINUTES = 60;

    public function __construct(public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirm your new Framework Cloud email');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.email-change', text: 'mail.email-change-text');
    }
}
