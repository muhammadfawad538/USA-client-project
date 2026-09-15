<?php

namespace App\Services\Storefront;

use App\Mail\GiftCardPurchased;
use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\GiftCardMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Issuing, checking and spending DV gift cards.
 *
 * A gift card is a bearer instrument: whoever can read the code can spend it. Three
 * consequences run through everything here.
 *
 * The code is shown exactly once, when it is issued, and only its hash is stored.
 * That means we cannot email someone their code again later, which is a real cost and
 * the right trade: a leaked database should not be a leaked float.
 *
 * Lookups are by hash, and a wrong code and an unknown code give the same answer, so
 * the balance form cannot be used to discover which codes exist.
 *
 * And every movement is written down with the balance that followed it. A dispute
 * about a gift card is a dispute about money we already took.
 */
class GiftCardService
{
    /** Unambiguous characters only: no O/0 or I/1 to mis-read over the phone. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Issue a card and return it with its one and only plain code.
     *
     * @return array{card: GiftCard, code: string}
     */
    public function issue(float $amount, string $currency, ?Customer $purchaser = null, ?int $validForMonths = 24): array
    {
        $code = $this->generateCode();

        $card = DB::transaction(function () use ($code, $amount, $currency, $purchaser, $validForMonths) {
            $card = GiftCard::create([
                'code_hash'       => $this->hash($code),
                'code_last_four'  => substr($code, -4),
                'initial_balance' => $amount,
                'balance'         => $amount,
                'currency'        => strtoupper($currency),
                'purchased_by'    => $purchaser?->id,
                'status'          => GiftCard::STATUS_ACTIVE,
                'expires_at'      => $validForMonths ? now()->addMonths($validForMonths) : null,
            ]);

            $card->movements()->create([
                'type'          => GiftCardMovement::TYPE_ISSUE,
                'amount'        => $amount,
                'balance_after' => $amount,
                'description'   => 'Gift card issued',
            ]);

            return $card;
        });

        // The only time the plain code exists. It is not stored and cannot be shown
        // again, which is the point of hashing it.
        return ['card' => $card, 'code' => $code];
    }

    /**
     * Buy a card for someone else and email them the code.
     *
     * No payment gateway is installed anywhere in this app yet (see
     * SubscriptionService's docblock for the same note) — this records the
     * purchase and issues the card, same as everything else here that "buys"
     * something today, without taking a real charge.
     *
     * The code goes straight to the recipient's inbox, never back to the
     * purchaser: issue() only ever hands the plain code back once, and a gift
     * is for the person receiving it, not the person buying it.
     *
     * @return array{card: GiftCard, code: string}
     */
    public function purchaseForRecipient(
        Customer $purchaser,
        float $amount,
        string $currency,
        string $recipientName,
        string $recipientEmail,
        ?string $message = null,
        int $validForMonths = 24,
    ): array {
        $issued = $this->issue($amount, $currency, $purchaser, $validForMonths);

        $issued['card']->update([
            'recipient_name'  => $recipientName,
            'recipient_email' => $recipientEmail,
            'gift_message'    => $message,
        ]);

        Mail::to($recipientEmail)->send(new GiftCardPurchased(
            $issued['code'],
            $amount,
            strtoupper($currency),
            $purchaser->name,
            $message,
        ));

        return $issued;
    }

    /** Find a card by the code someone typed, or null. */
    public function find(string $code): ?GiftCard
    {
        $code = $this->normalise($code);

        return $code === '' ? null : GiftCard::where('code_hash', $this->hash($code))->first();
    }

    /**
     * What a customer can see about a card from its code.
     *
     * Deliberately says the same thing for an unknown code and a cancelled one. The
     * balance form is public, so a different answer for each would turn it into a way
     * of discovering which codes exist.
     *
     * @return array{found: bool, balance: ?float, currency: ?string, status: string, message: string}
     */
    public function check(string $code): array
    {
        $card = $this->find($code);

        if ($card === null || $card->status === GiftCard::STATUS_CANCELLED) {
            return [
                'found'    => false,
                'balance'  => null,
                'currency' => null,
                'status'   => 'unknown',
                'message'  => __('We could not find a card with that code.'),
            ];
        }

        if ($card->hasExpired()) {
            return [
                'found'    => true,
                'balance'  => (float) $card->balance,
                'currency' => $card->currency,
                'status'   => 'expired',
                'message'  => __('This card expired on :date.', ['date' => $card->expires_at->format('j M Y')]),
            ];
        }

        return [
            'found'    => true,
            'balance'  => (float) $card->balance,
            'currency' => $card->currency,
            'status'   => $card->status,
            'message'  => (float) $card->balance > 0
                ? __('This card has :amount :currency remaining.', [
                    'amount'   => number_format((float) $card->balance, 2),
                    'currency' => $card->currency,
                ])
                : __('This card has been fully spent.'),
        ];
    }

    /**
     * Attach a card to an account so the holder can see it without the code again.
     *
     * First claim wins. A card already claimed by someone else is not re-attached:
     * the balance is theirs, and moving it would be taking it.
     */
    public function claim(string $code, Customer $customer): ?GiftCard
    {
        $card = $this->find($code);

        if ($card === null || ! $card->isSpendable()) {
            return null;
        }

        if ($card->claimed_by !== null && $card->claimed_by !== $customer->id) {
            return null;
        }

        $card->update(['claimed_by' => $customer->id]);

        return $card;
    }

    /**
     * Spend from a card.
     *
     * Partial by design — the client asked for a customer to "use what remains as part
     * of their checkout" — so this takes whatever is available up to the amount asked
     * for and reports how much it actually covered. Returns 0.0 when the card cannot
     * pay, having changed nothing.
     *
     * Currency has to match. Converting a gift card at checkout would mean deciding a
     * rate on money we already took, and a customer would rightly dispute it.
     */
    public function redeem(GiftCard $card, float $amount, string $currency, ?string $reference = null): float
    {
        if ($amount <= 0 || strtoupper($currency) !== $card->currency) {
            return 0.0;
        }

        return DB::transaction(function () use ($card, $amount, $reference) {
            $card = GiftCard::whereKey($card->id)->lockForUpdate()->first();

            if (! $card->isSpendable()) {
                return 0.0;
            }

            $taken = round(min($amount, (float) $card->balance), 2);

            if ($taken <= 0) {
                return 0.0;
            }

            $balance = round((float) $card->balance - $taken, 2);

            $card->update([
                'balance' => $balance,
                'status'  => $balance <= 0 ? GiftCard::STATUS_SPENT : GiftCard::STATUS_ACTIVE,
            ]);

            $card->movements()->create([
                'type'          => GiftCardMovement::TYPE_REDEEM,
                'amount'        => -$taken,
                'balance_after' => $balance,
                'description'   => 'Spent at checkout',
                'reference'     => $reference,
            ]);

            return $taken;
        });
    }

    /** Put value back, when an order paid for with a card is refunded. */
    public function refund(GiftCard $card, float $amount, ?string $reference = null): void
    {
        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($card, $amount, $reference) {
            $balance = round((float) $card->balance + $amount, 2);

            $card->update([
                'balance' => $balance,
                // A refund brings a spent card back to life; it holds value again.
                'status'  => $card->status === GiftCard::STATUS_CANCELLED
                    ? GiftCard::STATUS_CANCELLED
                    : GiftCard::STATUS_ACTIVE,
            ]);

            $card->movements()->create([
                'type'          => GiftCardMovement::TYPE_REFUND,
                'amount'        => $amount,
                'balance_after' => $balance,
                'description'   => 'Refunded to the card',
                'reference'     => $reference,
            ]);
        });
    }

    /** The cards attached to an account. */
    public function forCustomer(Customer $customer)
    {
        return GiftCard::where('claimed_by', $customer->id)->latest()->get();
    }

    private function generateCode(): string
    {
        $blocks = collect(range(1, 4))->map(
            fn () => collect(range(1, 4))->map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)])->implode('')
        );

        return $blocks->implode('-');
    }

    /** Typed codes arrive with stray spaces, lowercase and missing dashes. */
    private function normalise(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    /**
     * A fast hash rather than a password hash, on purpose.
     *
     * The code has far more entropy than a password and every lookup is by exact
     * match, so bcrypt would mean scanning the table one row at a time to find one
     * card. Fast and indexed, with the code itself never stored.
     */
    private function hash(string $code): string
    {
        return hash('sha256', $this->normalise($code).config('app.key'));
    }
}
