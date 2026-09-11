<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Sent on every login attempt with valid credentials, before the session is authenticated. */
class LoginOtp extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Your DigVault sign-in code'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.storefront.login-otp');
    }
}
