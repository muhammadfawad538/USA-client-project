<?php

namespace App\Services\Storefront;

use App\Models\Customer;
use App\Models\LoyaltyEntry;
use Illuminate\Support\Facades\DB;

/**
 * DV Gold: earning, spending and expiring.
 *
 * The rules are the client's, from the brand portfolio: five points per unit spent,
 * a hundred points worth one unit back, and points expire six months after they were
 * earned.
 *
 * Two decisions here are worth keeping.
 *
 * Points are spent oldest first. Any other order would burn points that had months
 * left while ones about to expire sat untouched, and the customer would lose them.
 *
 * Nothing is ever recalculated from a running total. Each earning carries what is
 * left of it, so a balance is a sum of live rows rather than a number that can drift
 * away from the history behind it. The first support ticket about loyalty will be
 * "where did my points go", and the ledger has to be able to answer it.
 */
class LoyaltyLedger
{
    /**
     * Award points for money spent.
     *
     * $multiplier is the subscriber rate (2x/3x) applied on top of the standard rate
     * during checkout/order fulfillment for an active subscription; it is the caller's
     * job to look that up (e.g. via SubscriptionService::pointsMultiplierFor()) since
     * the ledger itself has no notion of subscriptions. Defaults to 1.0 for everyone
     * else.
     *
     * Returns the entry, or null when the spend is too small to earn anything —
     * rounding a fraction of a point up would let repeated tiny orders mint points
     * out of nothing.
     */
    public function award(Customer $customer, float $amountSpent, ?string $reference = null, float $multiplier = 1.0): ?LoyaltyEntry
    {
        $points = (int) floor($amountSpent * $this->pointsPerUnit() * $multiplier);

        if ($points < 1) {
            return null;
        }

        return LoyaltyEntry::create([
            'customer_id'      => $customer->id,
            'type'             => LoyaltyEntry::TYPE_EARN,
            'points'           => $points,
            'points_remaining' => $points,
            'expires_at'       => now()->addMonths($this->expiryMonths()),
            'description'      => 'Earned on a purchase',
            'reference'        => $reference,
        ]);
    }

    /** What a customer holds right now, expired points excluded. */
    public function balance(Customer $customer): int
    {
        return (int) LoyaltyEntry::forCustomer($customer->id)->spendable()->sum('points_remaining');
    }

    /** What that balance is worth, in the retail currency. */
    public function value(Customer $customer): float
    {
        return round($this->balance($customer) / $this->pointsPerUnitValue(), 2);
    }

    /**
     * Spend points, oldest first.
     *
     * All or nothing: a partial redemption would leave a customer having paid points
     * for a discount they did not get. Returns false when the balance will not cover
     * it, having changed nothing.
     */
    public function redeem(Customer $customer, int $points, ?string $reference = null): bool
    {
        if ($points < 1 || $this->balance($customer) < $points) {
            return false;
        }

        DB::transaction(function () use ($customer, $points, $reference) {
            $outstanding = $points;

            // Oldest expiry first, so nothing is left to expire that could have been
            // spent. lockForUpdate keeps two concurrent redemptions from each seeing
            // the same points as available.
            $entries = LoyaltyEntry::forCustomer($customer->id)
                ->spendable()
                ->orderByRaw('expires_at is null, expires_at asc')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($entries as $entry) {
                if ($outstanding < 1) {
                    break;
                }

                $taken = min($outstanding, $entry->points_remaining);
                $entry->decrement('points_remaining', $taken);
                $outstanding -= $taken;
            }

            LoyaltyEntry::create([
                'customer_id'      => $customer->id,
                'type'             => LoyaltyEntry::TYPE_REDEEM,
                'points'           => -$points,
                'points_remaining' => 0,
                'description'      => 'Redeemed against a purchase',
                'reference'        => $reference,
            ]);
        });

        return true;
    }

    /**
     * Retire points that have run out of time.
     *
     * Written as its own ledger row rather than by quietly zeroing the earning, so a
     * customer asking where their points went can be shown when they expired instead
     * of being told they never had them.
     */
    public function expire(): int
    {
        $expired = 0;

        LoyaltyEntry::where('type', LoyaltyEntry::TYPE_EARN)
            ->where('points_remaining', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->chunkById(500, function ($entries) use (&$expired) {
                foreach ($entries as $entry) {
                    $points = $entry->points_remaining;

                    DB::transaction(function () use ($entry, $points) {
                        $entry->update(['points_remaining' => 0]);

                        LoyaltyEntry::create([
                            'customer_id'      => $entry->customer_id,
                            'type'             => LoyaltyEntry::TYPE_EXPIRE,
                            'points'           => -$points,
                            'points_remaining' => 0,
                            'description'      => 'Expired six months after being earned',
                            'reference'        => $entry->reference,
                        ]);
                    });

                    $expired += $points;
                }
            });

        return $expired;
    }

    /** Points about to run out, so the storefront can warn rather than surprise. */
    public function expiringSoon(Customer $customer, int $withinDays = 30): int
    {
        return (int) LoyaltyEntry::forCustomer($customer->id)
            ->spendable()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays($withinDays))
            ->sum('points_remaining');
    }

    /**
     * Where a customer stands, and what the next tier needs.
     *
     * Measured on points earned in total rather than the current balance, because a
     * tier is recognition of custom and spending points should not demote anyone.
     *
     * @return array{tier: string, earned: int, next: ?string, needed: int}
     */
    public function standing(Customer $customer): array
    {
        $earned = (int) LoyaltyEntry::forCustomer($customer->id)
            ->where('type', LoyaltyEntry::TYPE_EARN)
            ->sum('points');

        $tiers   = collect(config('loyalty.tiers', []))->sortBy('points')->values();
        $current = $tiers->last(fn ($tier) => $earned >= $tier['points']) ?? $tiers->first();
        $next    = $tiers->first(fn ($tier) => $tier['points'] > $earned);

        return [
            'tier'   => $current['name'] ?? 'Bronze',
            'earned' => $earned,
            'next'   => $next['name'] ?? null,
            'needed' => $next ? max(0, $next['points'] - $earned) : 0,
        ];
    }

    public function history(Customer $customer, int $limit = 25)
    {
        return LoyaltyEntry::forCustomer($customer->id)->latest('id')->limit($limit)->get();
    }

    private function pointsPerUnit(): float
    {
        return max(0.01, (float) config('loyalty.points_per_unit_spent', 2.5));
    }

    private function pointsPerUnitValue(): int
    {
        return max(1, (int) config('loyalty.points_per_unit_value', 100));
    }

    private function expiryMonths(): int
    {
        return max(1, (int) config('loyalty.expires_after_months', 6));
    }
}
