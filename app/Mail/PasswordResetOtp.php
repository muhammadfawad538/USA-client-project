<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Sent when a password-reset is requested, before the new-password form is reachable. */
class PasswordResetOtp extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Reset your DigVault password'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.storefront.password-reset-otp');
    }
}
