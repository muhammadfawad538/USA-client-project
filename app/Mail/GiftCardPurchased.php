<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent to the recipient of a gifted DV Gift Card, with the plain code.
 *
 * This is the one and only time the code exists in the clear — GiftCardService
 * never stores it — so it goes straight to whoever is meant to spend it rather
 * than being shown to the purchaser on-screen.
 */
class GiftCardPurchased extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $code,
        public readonly float $amount,
        public readonly string $currency,
        public readonly string $purchaserName,
        public readonly ?string $message = null,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __(':name sent you a DigVault Gift Card', ['name' => $this->purchaserName]));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.storefront.gift-card-purchased');
    }
}
