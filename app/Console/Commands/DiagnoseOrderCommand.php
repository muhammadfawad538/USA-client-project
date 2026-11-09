<?php

namespace App\Console\Commands;

use App\Models\G2GProductMapping;
use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Models\WebhookEvent;
use App\Services\Fulfilment\PurchasePreflight;
use App\Services\Marketplaces\MarketplaceCurrency;
use App\Services\Suppliers\SupplierRoutingEngine;
use Illuminate\Console\Command;

/**
 * Explains why an order was held, from what is stored. Read-only.
 *
 * Written for the "no supplier has stock" and "sold below cost" holds, which depend
 * on data that is only on the server. It writes nothing and, unless --live is given,
 * makes no API calls, so it is safe to run against any environment. Its output contains
 * no credentials, so it can be pasted into a ticket.
 */
class DiagnoseOrderCommand extends Command
{
    protected $signature = 'orders:diagnose {order_id : The marketplace order id} {--marketplace=g2g} {--live : Also ask G2G for the order\'s live details (read-only request)}';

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

        // Which webhooks G2G actually sent for this order. A missing order.api_delivery
        // is why "Push code" has no delivery id to use.
        $this->section('WEBHOOKS RECEIVED');
        $events = WebhookEvent::where('marketplace', $marketplace)->where('order_id', $order->order_id)->orderBy('id')->get();

        if ($events->isEmpty()) {
            $this->line('None recorded for this order.');
        } else {
            // Field names only, never values: enough to see whether G2G sent a
            // delivery_id, without printing any buyer data.
            $this->table(['received', 'event', 'status', 'delivery_id sent?', 'fields in message', 'error'], $events->map(function ($e) {
                $body = (array) ($e->payload['payload'] ?? $e->payload ?? []);

                return [
                    (string) $e->created_at, $e->event_type, $e->status,
                    $this->hasDeliveryId($body) ? 'YES' : 'no',
                    $this->shape($body) ?: '-',
                    \Illuminate\Support\Str::limit((string) $e->error, 80) ?: '-',
                ];
            })->all());
        }

        if ($this->option('live') && $marketplace === 'g2g') {
            $this->section('G2G LIVE ORDER DETAILS (read-only request)');
            $details = app(\App\Services\G2GService::class)->orderDetails((string) $order->order_id);

            if ($details === null) {
                $this->error('G2G did not return the order (unreachable, or not found).');
            } else {
                $payload = $details['payload'] ?? $details;
                foreach (['order_status', 'delivery_id', 'delivery_mode', 'order_payment_status', 'purchased_qty', 'delivered_qty'] as $key) {
                    $this->line(sprintf('  %-22s %s', $key, is_scalar($payload[$key] ?? null) ? $payload[$key] : '-'));
                }
                $this->line('  fields G2G returned: '.implode(', ', array_keys((array) $payload)));
            }
        }

        $this->section('MAPPING');
        $byOffer  = $order->offer_id ? G2GProductMapping::where('g2g_offer_id', $order->offer_id)->get() : collect();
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

    /** Field names only, nested ones as name{child, child}. Never prints a value. */
    private function shape(array $data, int $depth = 0): string
    {
        $parts = [];

        foreach ($data as $key => $value) {
            if (is_array($value) && $depth < 3) {
                // A list shows the fields of its first entry.
                $inner = array_is_list($value) ? (is_array($value[0] ?? null) ? $value[0] : []) : $value;
                $parts[] = $key.($inner === [] ? '[]' : '{'.$this->shape($inner, $depth + 1).'}');
            } else {
                $parts[] = (string) $key;
            }
        }

        return implode(', ', $parts);
    }

    /** Whether a delivery_id is anywhere in the message, at any depth. */
    private function hasDeliveryId(array $data): bool
    {
        $found = false;

        array_walk_recursive($data, function ($value, $key) use (&$found) {
            if ($key === 'delivery_id' && is_scalar($value) && trim((string) $value) !== '') {
                $found = true;
            }
        });

        return $found;
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->info('=== '.$title.' ===');
    }
}
