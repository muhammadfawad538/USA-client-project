<?php

namespace App\Services\Storefront;

use App\Models\Customer;
use App\Models\StoreCredit;
use App\Models\Subscription;
use App\Models\SubscriptionPerkClaim;
use Illuminate\Support\Facades\DB;

/**
 * Vault subscriptions: subscribing, cancelling, and looking up what a tier is
 * worth right now.
 *
 * No payment gateway is installed yet, so subscribe()/cancel() only change state
 * — no charge is taken here. Perks are read live from config/subscriptions.php by
 * tier rather than copied onto the subscription row, so a rate change applies to
 * every existing subscriber immediately instead of only new ones.
 */
class SubscriptionService
{
    public function __construct(
        private StoreCreditLedger $storeCredit,
        private GiftCardService $giftCards,
    ) {
    }

    /** Start a subscription. Grants the tier's one-time signup credit, if any. */
    public function subscribe(Customer $customer, string $tier, int $periodDays = 30): Subscription
    {
        $config = $this->tierConfig($tier);

        return DB::transaction(function () use ($customer, $tier, $config, $periodDays) {
            $subscription = Subscription::create([
                'customer_id'              => $customer->id,
                'tier'                     => $tier,
                'status'                   => Subscription::STATUS_ACTIVE,
                'price_amount'             => $config['price_amount'],
                'currency'                 => config('subscriptions.currency', 'USD'),
                'current_period_starts_at' => now(),
                'current_period_ends_at'   => now()->addDays($periodDays),
            ]);

            if (($config['signup_credit_amount'] ?? 0) > 0) {
                $this->storeCredit->grant(
                    $customer,
                    $config['signup_credit_amount'],
                    $subscription->currency,
                    StoreCredit::SOURCE_SIGNUP,
                    $config['credit_expiry_months'] ?? 3,
                    $subscription
                );
            }

            return $subscription;
        });
    }

    /** Cancel a subscription. Perks stop immediately; accrued points/credit are untouched. */
    public function cancel(Subscription $subscription): void
    {
        $subscription->update([
            'status'       => Subscription::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);
    }

    public function isActive(Customer $customer): bool
    {
        return $this->activeSubscription($customer) !== null;
    }

    /** The customer's current active subscription, if any. */
    public function activeSubscription(Customer $customer): ?Subscription
    {
        return Subscription::where('customer_id', $customer->id)
            ->where('status', Subscription::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('current_period_ends_at')->orWhere('current_period_ends_at', '>', now()))
            ->latest('id')
            ->first();
    }

    /**
     * What the customer is entitled to right now.
     *
     * A lookup only — applying the discount to a cart or the multiplier to an
     * order is checkout logic, not built here yet.
     *
     * @return array{tier: ?string, discount_percent: int, discount_max_items: int, points_multiplier: float, priority_support: bool}
     */
    public function perksFor(Customer $customer): array
    {
        $subscription = $this->activeSubscription($customer);

        if (! $subscription) {
            return [
                'tier'               => null,
                'discount_percent'   => 0,
                'discount_max_items' => 0,
                'points_multiplier'  => 1.0,
                'priority_support'   => false,
            ];
        }

        $config = $this->tierConfig($subscription->tier);

        return [
            'tier'               => $subscription->tier,
            'discount_percent'   => $config['discount_percent'],
            'discount_max_items' => $config['discount_max_items'],
            'points_multiplier'  => (float) $config['points_multiplier'],
            'priority_support'   => $config['priority_support'],
        ];
    }

    /** Convenience for LoyaltyLedger::award()'s $multiplier argument. */
    public function pointsMultiplierFor(Customer $customer): float
    {
        return (float) $this->perksFor($customer)['points_multiplier'];
    }

    /**
     * Grant the tier's monthly store credit for the subscription's current period.
     *
     * Returns null when the tier has no monthly credit, the subscription is not
     * active, or this period's credit was already granted.
     */
    public function issueMonthlyCredit(Subscription $subscription): ?StoreCredit
    {
        $config = $this->tierConfig($subscription->tier);
        $amount = $config['monthly_credit_amount'] ?? 0;

        if ($amount <= 0 || ! $subscription->isActive()) {
            return null;
        }

        $alreadyIssued = StoreCredit::where('subscription_id', $subscription->id)
            ->where('source', StoreCredit::SOURCE_MONTHLY)
            ->where('created_at', '>=', $subscription->current_period_starts_at)
            ->exists();

        if ($alreadyIssued) {
            return null;
        }

        return $this->storeCredit->grant(
            $subscription->customer,
            $amount,
            $subscription->currency,
            StoreCredit::SOURCE_MONTHLY,
            $config['credit_expiry_months'] ?? 3,
            $subscription
        );
    }

    /**
     * Claim the tier's one-time DV Gift Card perk (Gold/Diamond).
     *
     * Returns null when the tier has no claimable card or it has already been
     * claimed for this subscription -- one claim per subscription, regardless of
     * whether it was kept or sent (checked before either path below).
     *
     * $recipient, when given a non-empty 'email', sends the card straight to that
     * person via the same purchaseForRecipient() a paid gift-card purchase uses --
     * nothing here duplicates its issuing/emailing logic. With no recipient email,
     * this keeps today's self-issue behavior, code shown once in the response.
     *
     * The amount and expiry always come from the tier's own config, never from
     * $recipient or any other caller-supplied value.
     *
     * @param array{name?: ?string, email?: ?string, message?: ?string}|null $recipient
     * @return array{card: \App\Models\GiftCard, code: string}|null
     */
    public function claimGiftCard(Subscription $subscription, ?array $recipient = null): ?array
    {
        $config = $this->tierConfig($subscription->tier);
        $amount = $config['claimable_gift_card_amount'] ?? 0;

        if ($amount <= 0) {
            return null;
        }

        $alreadyClaimed = SubscriptionPerkClaim::where('subscription_id', $subscription->id)
            ->where('perk_type', SubscriptionPerkClaim::PERK_GIFT_CARD)
            ->exists();

        if ($alreadyClaimed) {
            return null;
        }

        $recipientEmail = trim((string) ($recipient['email'] ?? ''));
        $expiryMonths   = $config['gift_card_expiry_months'] ?? 6;

        return DB::transaction(function () use ($subscription, $amount, $expiryMonths, $recipientEmail, $recipient) {
            $issued = $recipientEmail !== ''
                ? $this->giftCards->purchaseForRecipient(
                    $subscription->customer,
                    $amount,
                    $subscription->currency,
                    trim((string) ($recipient['name'] ?? '')),
                    $recipientEmail,
                    $recipient['message'] ?? null,
                    $expiryMonths
                )
                : $this->giftCards->issue(
                    $amount,
                    $subscription->currency,
                    $subscription->customer,
                    $expiryMonths
                );

            SubscriptionPerkClaim::create([
                'subscription_id' => $subscription->id,
                'perk_type'       => SubscriptionPerkClaim::PERK_GIFT_CARD,
                'gift_card_id'    => $issued['card']->id,
                'claimed_at'      => now(),
            ]);

            return $issued;
        });
    }

    private function tierConfig(string $tier): array
    {
        $config = config('subscriptions.tiers.'.$tier);

        if (! $config) {
            throw new \InvalidArgumentException("Unknown subscription tier \"{$tier}\".");
        }

        return $config;
    }
}
