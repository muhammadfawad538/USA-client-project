<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Sent once, right after registration, to confirm the customer owns the address. */
class AccountVerificationOtp extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Verify your DigVault account'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.storefront.account-verification-otp');
    }
}
