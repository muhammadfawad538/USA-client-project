<?php

namespace App\Services\Storefront;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\LoyaltyEntry;

/**
 * What a subscriber's perks are worth against one basket.
 *
 * No checkout exists yet (see SubscriptionService's docblock) — this is the
 * calculation a future checkout controller calls, built now so the numbers are
 * settled ahead of that work. evaluate() only computes; applyStoreCredit() and
 * awardPoints() are the two steps that actually change anything, and a real
 * checkout would only call them once an order is confirmed, not on every basket
 * view.
 *
 * Two things worth keeping straight:
 *
 * "Non-sale item" has no meaning in the schema yet — Product and CartItem carry
 * no sale/discount flag — so every line in the basket is eligible for the flat
 * discount today. The top N by line value (unit_price * quantity) get it, which
 * is what "the top 5 highest-priced items" can mean without that flag.
 *
 * Points are earned on the amount after the discount, not after store credit.
 * The discount is a real reduction in what the order is worth; paying part of
 * an order with store credit already earned is still spending that much value,
 * so it should not shrink what is earned this time.
 */
class CheckoutPerkEngine
{
    public function __construct(
        private SubscriptionService $subscriptions,
        private StoreCreditLedger $storeCredit,
        private LoyaltyLedger $loyalty,
    ) {
    }

    /**
     * @return array{
     *   tier: ?string,
     *   subtotal: float,
     *   discount_percent: int,
     *   discount_amount: float,
     *   discounted_item_ids: int[],
     *   after_discount: float,
     *   store_credit_available: float,
     *   store_credit_applicable: float,
     *   amount_due: float,
     *   points_multiplier: float,
     *   points_eligible_amount: float,
     * }
     */
    public function evaluate(Customer $customer, Cart $cart): array
    {
        $perks    = $this->subscriptions->perksFor($customer);
        $currency = $cart->currency();
        $subtotal = $cart->total() ?? 0.0;

        $discount      = $this->discount($cart, $perks);
        $afterDiscount = round(max(0, $subtotal - $discount['amount']), 2);

        $creditAvailable = $currency ? $this->storeCredit->balance($customer, $currency) : 0.0;
        $creditApplicable = round(min($creditAvailable, $afterDiscount), 2);

        return [
            'tier'                    => $perks['tier'],
            'subtotal'                => $subtotal,
            'discount_percent'        => $discount['percent'],
            'discount_amount'         => $discount['amount'],
            'discounted_item_ids'     => $discount['item_ids'],
            'after_discount'          => $afterDiscount,
            'store_credit_available'  => $creditAvailable,
            'store_credit_applicable' => $creditApplicable,
            'amount_due'              => round($afterDiscount - $creditApplicable, 2),
            'points_multiplier'       => $perks['points_multiplier'],
            'points_eligible_amount'  => $afterDiscount,
        ];
    }

    /** Spend store credit for a confirmed order. See StoreCreditLedger::redeem(). */
    public function applyStoreCredit(Customer $customer, float $amount, string $currency, ?string $reference = null): float
    {
        return $this->storeCredit->redeem($customer, $amount, $currency, $reference);
    }

    /** Award DV Gold for a confirmed order, at the subscriber's multiplier. See LoyaltyLedger::award(). */
    public function awardPoints(Customer $customer, float $pointsEligibleAmount, float $multiplier, ?string $reference = null): ?LoyaltyEntry
    {
        return $this->loyalty->award($customer, $pointsEligibleAmount, $reference, $multiplier);
    }

    /**
     * @return array{percent: int, amount: float, item_ids: int[]}
     */
    private function discount(Cart $cart, array $perks): array
    {
        $percent  = (int) ($perks['discount_percent'] ?? 0);
        $maxItems = (int) ($perks['discount_max_items'] ?? 0);

        if ($percent <= 0 || $maxItems <= 0 || $cart->items->isEmpty()) {
            return ['percent' => 0, 'amount' => 0.0, 'item_ids' => []];
        }

        $eligible = $cart->items
            ->sortByDesc(fn ($item) => $item->lineTotal())
            ->take($maxItems);

        $amount = $eligible->sum(fn ($item) => round($item->lineTotal() * $percent / 100, 2));

        return [
            'percent'  => $percent,
            'amount'   => round($amount, 2),
            'item_ids' => $eligible->pluck('id')->values()->all(),
        ];
    }
}
