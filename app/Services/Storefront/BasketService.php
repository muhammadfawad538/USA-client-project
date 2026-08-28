<?php

namespace App\Services\Storefront;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\Product;
use App\Services\Catalog\Regions;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

/**
 * The basket, and the rules about what may go in it.
 *
 * Two of those rules matter more than the rest:
 *
 * A basket belongs to a session before it belongs to anyone, so a shopper can fill
 * one and decide about registering afterwards. Signing in adopts what they already
 * had; throwing it away at the login screen is how a sale becomes an abandoned cart.
 *
 * Nothing enters a basket that the shopper is not allowed to buy. A region-locked key
 * added while browsing one region must not survive a switch to another, or the
 * catalogue rules would hold everywhere except the one place money changes hands.
 */
class BasketService
{
    private const SESSION_KEY = 'storefront.cart';

    public function __construct(
        private readonly StorefrontCatalog $catalogue,
        private readonly StorefrontPrice $prices,
        private readonly StorefrontVisitor $visitor,
    ) {}

    /** The current basket, created on first use. */
    public function current(): Cart
    {
        $customer = auth('customer')->user();

        if ($customer instanceof Customer) {
            $cart = Cart::firstOrCreate(
                ['customer_id' => $customer->id],
                ['session_token' => $this->token()],
            );

            return $cart->load('items.product');
        }

        return Cart::firstOrCreate(['session_token' => $this->token()])->load('items.product');
    }

    /**
     * Add a product, or increase what is already there.
     *
     * Returns null when the product is not one this shopper may buy — the same
     * visibility rules the catalogue pages use, applied again here because a form
     * post is not bound by what a page happened to render.
     */
    public function add(string $slug, int $quantity = 1): ?CartItem
    {
        $product = $this->catalogue->findVisible($slug, $this->visitor->region());

        if ($product === null || ! $product->hasLiveSupply()) {
            return null;
        }

        $price = $this->prices->forDisplay($product, $this->visitor->currency());

        if ($price['amount'] === null) {
            return null;   // nothing we can quote is nothing we can sell
        }

        $cart = $this->current();
        $item = $cart->items()->firstWhere('product_id', $product->id);

        if ($item) {
            $item->increment('quantity', max(1, $quantity));

            return $item->refresh();
        }

        return $cart->items()->create([
            'product_id' => $product->id,
            'quantity'   => max(1, $quantity),
            'unit_price' => $price['amount'],
            'currency'   => $price['currency'],
        ]);
    }

    public function updateQuantity(int $itemId, int $quantity): void
    {
        $item = $this->current()->items()->find($itemId);

        if ($item === null) {
            return;
        }

        $quantity < 1 ? $item->delete() : $item->update(['quantity' => $quantity]);
    }

    public function remove(int $itemId): void
    {
        $this->current()->items()->where('id', $itemId)->delete();
    }

    public function clear(): void
    {
        $this->current()->items()->delete();
    }

    /**
     * Take over a session basket when someone signs in.
     *
     * Merged rather than replaced. A customer with a saved basket who adds something
     * as a guest and then logs in should end up with both, not whichever the code
     * happened to look at first.
     */
    public function adoptSessionCart(Customer $customer): void
    {
        $guest = Cart::where('session_token', $this->token())->whereNull('customer_id')->first();

        if ($guest === null) {
            return;
        }

        $owned = Cart::firstOrCreate(['customer_id' => $customer->id], ['session_token' => Str::random(48)]);

        foreach ($guest->items as $item) {
            $existing = $owned->items()->firstWhere('product_id', $item->product_id);

            $existing
                ? $existing->increment('quantity', $item->quantity)
                : $owned->items()->create($item->only(['product_id', 'quantity', 'unit_price', 'currency']));
        }

        $guest->items()->delete();
        $guest->delete();

        Session::put(self::SESSION_KEY, $owned->session_token);
    }

    /**
     * Lines the shopper may no longer buy.
     *
     * A basket outlives the page it was filled from: a region can be switched, stock
     * can run out, a supplier can drop a product. Rather than removing lines behind
     * the shopper's back, they are reported so the basket can say what changed.
     *
     * @return array<int, array{item: CartItem, reason: string}>
     */
    public function problems(Cart $cart): array
    {
        $problems = [];
        $region   = $this->visitor->region();

        foreach ($cart->items as $item) {
            $product = $item->product;

            if ($product === null) {
                $problems[] = ['item' => $item, 'reason' => 'This product is no longer in the catalogue.'];
                continue;
            }

            /*
             * Stock before region, and the order matters.
             *
             * A product that has gone out of stock also fails the visibility check,
             * because the catalogue only shows what can actually be supplied. Asking
             * about region first would tell a shopper their basket is wrong for where
             * they live when the truth is that it sold out, which sends them to change
             * a setting that will not help.
             */
            if (! $product->hasLiveSupply()) {
                $problems[] = ['item' => $item, 'reason' => 'This has gone out of stock.'];
                continue;
            }

            if ($this->catalogue->findVisible($product->slug, $region) === null) {
                $problems[] = [
                    'item'   => $item,
                    'reason' => Regions::isWorldwide($product->region_code) || blank($product->region_code)
                        ? 'This is not available in the region you are shopping from.'
                        : 'This one is only sold in '.Regions::name($product->region_code).'.',
                ];
            }
        }

        return $problems;
    }

    /** The session's basket token, created once and kept. */
    private function token(): string
    {
        $token = Session::get(self::SESSION_KEY);

        if (! is_string($token) || $token === '') {
            $token = Str::random(48);
            Session::put(self::SESSION_KEY, $token);
        }

        return $token;
    }
}
