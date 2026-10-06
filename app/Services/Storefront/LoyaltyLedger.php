<?php

namespace App\Services\Storefront;

use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\StoreCredit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * DV Gold: earning, spending and expiring.
 *
 * The rules are the client's, from config/loyalty.php: points earned per unit spent,
 * a hundred points worth one unit back, and points expire a configured number of
 * months after they were earned (currently 5 points per $2 spent / 3 months).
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
     * Fixed points -> store credit milestones, exactly as the client specified.
     *
     * Deliberately not a formula: a customer (or a tampered request) must never be
     * able to redeem an arbitrary point amount for a proportional credit. Only these
     * three exact amounts exist.
     */
    private const MILESTONES = [
        500  => 5.00,
        1000 => 10.00,
        2000 => 20.00,
    ];

    public function __construct(private StoreCreditLedger $storeCredit)
    {
    }

    /** The published milestones, for the storefront page to render. */
    public static function milestones(): array
    {
        return self::MILESTONES;
    }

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
     * Redeem one of the fixed points milestones (500/1000/2000) for store credit.
     *
     * Reuses redeem() as-is for the points side -- oldest-expiry-first, row-locked,
     * all-or-nothing -- rather than touching LoyaltyEntry rows directly. The points
     * spend and the store credit grant are wrapped in one transaction (redeem()'s own
     * transaction becomes a savepoint within it), so a failure on either side leaves
     * neither the points nor the credit changed.
     *
     * $points must be exactly one of self::MILESTONES -- never a value computed from
     * a request, since that would let a tampered request redeem an arbitrary amount.
     *
     * @throws InvalidArgumentException when $points is not a published milestone
     */
    public function redeemMilestone(Customer $customer, int $points): ?StoreCredit
    {
        if (! isset(self::MILESTONES[$points])) {
            throw new InvalidArgumentException("\"{$points}\" is not a valid DV Gold redemption milestone.");
        }

        return DB::transaction(function () use ($customer, $points) {
            if (! $this->redeem($customer, $points, 'loyalty_milestone:'.$points)) {
                return null;
            }

            return $this->storeCredit->grant(
                $customer,
                self::MILESTONES[$points],
                $customer->currency ?: 'USD',
                StoreCredit::SOURCE_LOYALTY_REDEMPTION
            );
        });
    }

    /**
     * A manual admin correction -- a goodwill credit or a fix for a support
     * dispute -- recorded through the existing TYPE_ADJUST entry type rather
     * than as a disguised earning or redemption.
     *
     * A positive $points credits the account: a new, immediately spendable entry
     * (no expiry -- an admin correction should not quietly vanish on the
     * standard earning schedule). A negative $points debits it: spent oldest
     * first across every spendable entry (earnings and prior positive
     * adjustments alike) the exact same way redeem() already does, and refused
     * if the balance cannot cover it, so an adjustment can never push a balance
     * negative.
     *
     * @throws InvalidArgumentException when $points is 0
     */
    public function adjust(Customer $customer, int $points, string $description, ?string $reference = null): LoyaltyEntry
    {
        if ($points === 0) {
            throw new InvalidArgumentException('An adjustment of 0 points does nothing.');
        }

        if ($points > 0) {
            return LoyaltyEntry::create([
                'customer_id'      => $customer->id,
                'type'             => LoyaltyEntry::TYPE_ADJUST,
                'points'           => $points,
                'points_remaining' => $points,
                'expires_at'       => null,
                'description'      => $description,
                'reference'        => $reference,
            ]);
        }

        $debit = abs($points);

        if ($this->balance($customer) < $debit) {
            throw new InvalidArgumentException("Cannot deduct {$debit} points: the customer only holds {$this->balance($customer)}.");
        }

        return DB::transaction(function () use ($customer, $debit, $description, $reference) {
            $this->spendOldestFirst($customer, $debit);

            return LoyaltyEntry::create([
                'customer_id'      => $customer->id,
                'type'             => LoyaltyEntry::TYPE_ADJUST,
                'points'           => -$debit,
                'points_remaining' => 0,
                'description'      => $description,
                'reference'        => $reference,
            ]);
        });
    }

    /**
     * Decrement spendable entries oldest-expiry-first until $points is covered.
     *
     * The same selection and locking redeem() already uses, kept as its own
     * method only so adjust()'s debit path can reuse it without touching
     * redeem() itself or duplicating its row-locking query.
     */
    private function spendOldestFirst(Customer $customer, int $points): void
    {
        $outstanding = $points;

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
                            'description'      => 'Loyalty points expired after reaching their expiry date.',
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
