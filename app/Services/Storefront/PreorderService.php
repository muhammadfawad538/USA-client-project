<?php

namespace App\Services\Storefront;

use App\Models\Customer;
use App\Models\Preorder;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reserving titles before they launch, and releasing them when they do.
 *
 * The client's ask in full: pre-orders follow the catalogue filters, push to the
 * storefront automatically on release, and fulfil reservations placed beforehand.
 *
 * A reservation holds its price. That is the entire promise being made — today's
 * price for tomorrow's release — so nothing here recalculates it later.
 */
class PreorderService
{
    public function __construct(
        private readonly StorefrontCatalog $catalogue,
        private readonly StorefrontPrice $prices,
        private readonly StorefrontVisitor $visitor,
    ) {}

    /** Upcoming titles this visitor may see, under the same catalogue rules. */
    public function upcoming(?string $region, int $perPage = 24)
    {
        return $this->catalogue->visibleTo($region, includePreorders: true)
            ->where('is_preorder', true)
            ->reorder()
            ->orderByRaw('release_date is null, release_date asc')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Reserve a title.
     *
     * Goes through the same visibility rules as any other product, so a pre-order is
     * not a way around the region rules. One reservation per customer per title: a
     * second click is a quantity change, not a second row.
     */
    public function reserve(Customer $customer, string $slug, int $quantity = 1): ?Preorder
    {
        $product = $this->catalogue->findVisible($slug, $this->visitor->region(), includePreorders: true);

        if ($product === null || ! $product->is_preorder) {
            return null;
        }

        $price = $this->prices->forDisplay($product, $this->visitor->currency());

        if ($price['amount'] === null) {
            return null;
        }

        $existing = Preorder::where('customer_id', $customer->id)
            ->where('product_id', $product->id)
            ->first();

        if ($existing) {
            // The price stays as first agreed. Someone adjusting a quantity is not
            // renegotiating what they were promised.
            $existing->update(['quantity' => max(1, $quantity), 'status' => Preorder::STATUS_RESERVED]);

            return $existing->fresh();
        }

        return Preorder::create([
            'customer_id' => $customer->id,
            'product_id'  => $product->id,
            'quantity'    => max(1, $quantity),
            'unit_price'  => $price['amount'],
            'currency'    => $price['currency'],
            'status'      => Preorder::STATUS_RESERVED,
        ]);
    }

    public function cancel(Customer $customer, string $reference): bool
    {
        $preorder = Preorder::where('customer_id', $customer->id)
            ->where('reference', $reference)
            ->whereIn('status', [Preorder::STATUS_RESERVED, Preorder::STATUS_READY])
            ->first();

        if ($preorder === null) {
            return false;
        }

        $preorder->update(['status' => Preorder::STATUS_CANCELLED]);

        return true;
    }

    public function forCustomer(Customer $customer)
    {
        return Preorder::with('product')->where('customer_id', $customer->id)->latest()->get();
    }

    /**
     * Release everything whose date has arrived.
     *
     * Two things happen together and they belong together: the product stops being a
     * pre-order, so the storefront sells it normally and the marketplaces may list it;
     * and every reservation against it becomes ready to complete.
     *
     * "Ready" rather than "fulfilled" on purpose. Nothing has been paid for yet —
     * checkout does not exist — and marking a reservation delivered when no money has
     * moved and no key has been sent would be a lie in the one place it matters.
     *
     * @return array{released: int, reservations: int}
     */
    public function releaseDueTitles(): array
    {
        $released = 0;
        $reserved = 0;

        Product::query()
            ->where('is_preorder', true)
            ->whereNotNull('release_date')
            ->whereDate('release_date', '<=', now())
            ->chunkById(200, function ($products) use (&$released, &$reserved) {
                foreach ($products as $product) {
                    DB::transaction(function () use ($product, &$released, &$reserved) {
                        $product->forceFill(['is_preorder' => false])->saveQuietly();
                        $released++;

                        $reserved += Preorder::where('product_id', $product->id)
                            ->where('status', Preorder::STATUS_RESERVED)
                            ->update([
                                'status'      => Preorder::STATUS_READY,
                                'released_at' => now(),
                            ]);
                    });

                    Log::info(sprintf('[PREORDER] "%s" released and is now on general sale.', $product->name));
                }
            });

        return ['released' => $released, 'reservations' => $reserved];
    }
}
