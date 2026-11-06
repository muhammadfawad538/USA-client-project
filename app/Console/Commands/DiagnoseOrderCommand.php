<?php

namespace App\Console\Commands;

use App\Models\G2GProductMapping;
use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Fulfilment\PurchasePreflight;
use App\Services\Marketplaces\MarketplaceCurrency;
use App\Services\Suppliers\SupplierRoutingEngine;
use Illuminate\Console\Command;

/**
 * Explains why an order was held, from what is stored. Read-only.
 *
 * Written for the "no supplier has stock" and "sold below cost" holds, which depend
 * on data that is only on the server. It makes no API calls and writes nothing, so it
 * is safe to run against any environment, and its output contains no credentials, so
 * it can be pasted into a ticket.
 */
class DiagnoseOrderCommand extends Command
{
    protected $signature = 'orders:diagnose {order_id : The marketplace order id} {--marketplace=g2g}';

    protected $description = 'Read-only: explain why an order was held (mapping, supplier offers, currency, cost)';

    public function handle(SupplierRoutingEngine $routing, PurchasePreflight $preflight): int
    {
        $marketplace = (string) $this->option('marketplace');
        $order = MarketplaceOrder::reference($marketplace, (string) $this->argument('order_id'))->first();

        if (! $order) {
            $this->error('No such order in this database. Check the id, and that you are on the right environment.');

            return self::FAILURE;
        }

        $this->section('ORDER');
        $this->table(['field', 'value'], collect([
            'order_id'           => $order->order_id,
            'order_status'       => $order->order_status,
            'fulfillment_status' => $order->fulfillment_status,
            'hold_code'          => $order->fulfillment_hold_code,
            'hold_reason'        => $order->fulfillment_error,
            'g2g product_id'     => $order->product_id,
            'g2g offer_id'       => $order->offer_id,
            'purchased_qty'      => $order->purchased_qty,
            'unit_price'         => $order->unit_price,
            'amount'             => $order->amount,
            'currency'           => $order->currency,
            'checkout_currency'  => $order->checkout_currency,
            'offer_currency'     => $order->offer_currency,
            'delivery_id saved'  => empty($order->g2g_delivery_id) ? 'no' : 'yes',
        ])->map(fn ($v, $k) => [$k, (string) ($v ?? '-')])->values()->all());

        if ($order->checkout_currency && $order->offer_currency && $order->checkout_currency !== $order->offer_currency) {
            $this->warn('checkout_currency and offer_currency DIFFER. unit_price is in only one of them, and the '
                .'below-cost check assumes '.(MarketplaceCurrency::resolve($order->only(['checkout_currency', 'offer_currency', 'currency'])) ?? '?').'.');
        }

        $this->section('MAPPING');
        $byOffer   = $order->offer_id ? G2GProductMapping::where('g2g_offer_id', $order->offer_id)->get() : collect();
        $byProduct = $order->product_id ? G2GProductMapping::where('g2g_product_id', $order->product_id)->get() : collect();
        $this->line('Mappings matching the offer id:   '.$byOffer->count());
        $this->line('Mappings matching the product id: '.$byProduct->count().($byProduct->count() > 1 ? '  (AMBIGUOUS: one G2G item covers several of our listings)' : ''));

        $mapping = $byOffer->count() === 1 ? $byOffer->first() : ($byProduct->count() === 1 ? $byProduct->first() : null);

        if (! $mapping) {
            $this->error('No single mapping resolves this order, so the product is unknown.');

            return self::SUCCESS;
        }

        $product = Product::find($mapping->product_id);

        if (! $product) {
            $this->error('The mapping points at product '.$mapping->product_id.', which no longer exists.');

            return self::SUCCESS;
        }

        $this->line(sprintf('Resolved to product #%d "%s" (slug: %s)', $product->id, $product->name, $product->slug ?: 'NONE'));
        $this->line(sprintf('Listed face value: %s %s | product face value now: %s %s',
            $mapping->face_value_amount ?? '-', $mapping->face_value_currency ?? '-',
            $product->face_value_amount ?? '-', $product->face_value_currency ?? '-'));

        $this->section('SUPPLIER OFFERS FOR THIS PRODUCT');
        $offers = SupplierProductOffer::where('product_id', $product->id)->get();

        if ($offers->isEmpty()) {
            $this->error('There are NO supplier offers stored for this product, so routing finds nothing to buy.');
        }

        $routable = $routing->rankedOffers($product->id)->pluck('id')->all();

        $this->table(
            ['supplier', 'sku', 'currency', 'cost', 'cost_usd', 'in_stock', 'paused', 'last_synced', 'used by routing?', 'why not'],
            $offers->map(function ($o) use ($routable) {
                $why = [];
                if (! $o->stock_available) { $why[] = 'marked out of stock'; }
                if ($o->is_paused) { $why[] = 'paused'; }
                if ($o->supplier_key === 'relograde' && strtoupper((string) $o->currency) !== 'EUR') { $why[] = 'Relograde offer not in EUR (routing only accepts EUR)'; }
                if (empty($o->supplier_sku)) { $why[] = 'no supplier SKU'; }

                return [
                    $o->supplier_key, $o->supplier_sku ?: '-', strtoupper((string) $o->currency), $o->cost_price,
                    $o->cost_price_usd, $o->stock_available ? 'yes' : 'no', $o->is_paused ? 'yes' : 'no',
                    (string) ($o->last_synced_at ?? '-'), in_array($o->id, $routable, true) ? 'YES' : 'no', implode('; ', $why) ?: '-',
                ];
            })->all()
        );

        $this->section('BELOW-COST CHECK');
        $qty          = max(1, (int) $order->purchased_qty);
        $costCurrency = $preflight->costCurrency($product);
        $expected     = $preflight->expectedCost($product, $qty, $costCurrency);
        $this->line('Expected cost: '.($expected !== null ? number_format($expected, 2).' '.$costCurrency : 'unknown (no usable offer)'));

        if ($expected !== null && $order->unit_price > 0) {
            foreach (array_filter(array_unique([$order->checkout_currency, $order->offer_currency, $order->currency])) as $cur) {
                $rev = $preflight->convert((float) $order->unit_price * $qty, strtoupper($cur), $costCurrency);
                $this->line(sprintf('  If unit_price is in %s: revenue = %s %s  -> %s',
                    strtoupper($cur), $rev !== null ? number_format($rev, 2) : 'n/a (no rate)', $costCurrency,
                    $rev === null ? 'no comparison' : ($expected > $rev ? 'HELD as below cost' : 'passes')));
            }
            $this->line('If only one reading makes the order pass, that is the currency G2G meant.');
        }

        return self::SUCCESS;
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->info('=== '.$title.' ===');
    }
}
