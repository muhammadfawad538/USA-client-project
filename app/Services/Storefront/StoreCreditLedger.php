<?php

namespace App\Services\Storefront;

use App\Models\Customer;
use App\Models\StoreCredit;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;

/**
 * Subscription store credit: granting, spending and expiring.
 *
 * Unlike loyalty points (all-or-nothing, spent in whole points), store credit is
 * money and is spent like the DV gift cards: partially, oldest-expiry first, and
 * a redeem() reports back however much it actually covered rather than failing
 * the whole amount for want of a few cents.
 */
class StoreCreditLedger
{
    /** Grant credit. Returns null when the amount is not positive. */
    public function grant(
        Customer $customer,
        float $amount,
        string $currency,
        string $source,
        ?int $expiryMonths = 3,
        ?Subscription $subscription = null,
    ): ?StoreCredit {
        if ($amount <= 0) {
            return null;
        }

        return StoreCredit::create([
            'customer_id'      => $customer->id,
            'subscription_id'  => $subscription?->id,
            'amount'           => $amount,
            'amount_remaining' => $amount,
            'currency'         => strtoupper($currency),
            'source'           => $source,
            'expires_at'       => $expiryMonths ? now()->addMonths($expiryMonths) : null,
        ]);
    }

    /** What a customer holds right now, in one currency, expired grants excluded. */
    public function balance(Customer $customer, string $currency): float
    {
        return (float) StoreCredit::forCustomer($customer->id)
            ->spendable()
            ->where('currency', strtoupper($currency))
            ->sum('amount_remaining');
    }

    /**
     * Spend credit, oldest-expiry first, up to $amount.
     *
     * Partial by design, like a gift card: returns however much of $amount this
     * covered (0.0 when none), having changed nothing when nothing could be taken.
     */
    public function redeem(Customer $customer, float $amount, string $currency, ?string $reference = null): float
    {
        if ($amount <= 0) {
            return 0.0;
        }

        $currency = strtoupper($currency);

        return DB::transaction(function () use ($customer, $amount, $currency, $reference) {
            $outstanding = $amount;
            $taken       = 0.0;

            $grants = StoreCredit::forCustomer($customer->id)
                ->spendable()
                ->where('currency', $currency)
                ->orderByRaw('expires_at is null, expires_at asc')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($grants as $grant) {
                if ($outstanding <= 0) {
                    break;
                }

                $take = round(min($outstanding, (float) $grant->amount_remaining), 2);

                if ($take <= 0) {
                    continue;
                }

                $grant->decrement('amount_remaining', $take);
                $outstanding -= $take;
                $taken += $take;
            }

            return $taken;
        });
    }

    /** Retire grants that have run out of time. Returns the total amount expired. */
    public function expire(): float
    {
        $expired = 0.0;

        StoreCredit::where('amount_remaining', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->chunkById(500, function ($grants) use (&$expired) {
                foreach ($grants as $grant) {
                    $expired += (float) $grant->amount_remaining;
                    $grant->update(['amount_remaining' => 0]);
                }
            });

        return $expired;
    }
}
