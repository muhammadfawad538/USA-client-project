<?php

namespace Tests\Feature;

use App\Services\Suppliers\Connectors\KeybinConnector;
use App\Services\Suppliers\Data\DeliveredItem;
use App\Services\Suppliers\Data\SupplierOrderResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Keybin — a marketplace of many merchants rather than a single supplier.
 *
 * A Keybin product is a title with a list of merchant listings beneath it, each
 * with its own price, stock and seller. Choosing well is the whole integration: a
 * sample of thirty products carried one thousand seven hundred and ninety listings
 * between them, around sixty sellers per title.
 *
 * The client's rules, tested here: merchants rated 4.5 and above, active listings
 * with real stock, one listing per product, and instant delivery only.
 */
class KeybinConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.keybin.net';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        config([
            'services.keybin.api_key'              => 'test-token',
            'services.keybin.base_url'             => self::API,
            'services.keybin.min_merchant_rating'  => 4.5,
            'services.keybin.min_merchant_orders'  => 100,
            'services.keybin.max_bad_keys_percent' => 2,
        ]);
    }

    private function connector(): KeybinConnector
    {
        return new KeybinConnector();
    }

    /** A merchant listing shaped like the real API returns. */
    private function listing(array $o = []): array
    {
        return array_merge([
            'id'            => 'listing-1',
            'isActive'      => true,
            'activeStock'   => 5,
            'declaredStock' => 5,
            'canDeliver'    => true,
            'price'         => ['price' => 16.0, 'tierPrice' => 15.5, 'currency' => 'EUR'],
            'merchant'      => [
                'id'     => 6178,
                'name'   => 'Keybin2533',
                'rating' => [
                    'rating'            => 5,
                    'numberOfOrders'    => 351,
                    'refundsNumber'     => 0,
                    'badKeysPercentage' => 0,
                ],
            ],
        ], $o);
    }

    private function product(array $o = []): array
    {
        return array_merge([
            'id'         => '10000000001',
            'name'       => 'Minecraft: Windows 10 Edition (PC) - Microsoft Key - GLOBAL',
            'type'       => 'key',
            'isReleased' => true,
            'platform'   => ['code' => 'MICROSOFT_STORE', 'name' => 'Microsoft Store'],
            'region'     => ['code' => 'global', 'name' => 'Global'],
            'publisher'  => 'Mojang',
            'listings'   => [$this->listing()],
        ], $o);
    }

    /** Walk one page of catalogue, as the sync job does. */
    private function walk(array $products): array
    {
        Http::fake([
            self::API.'/v1/products?*' => Http::response(['data' => $products, 'total' => count($products)]),
        ]);

        return iterator_to_array($this->connector()->getCatalog(), false);
    }

    // ---------------------------------------------------------- region locks

    /**
     * Keybin marks region-locked cards as global, and its own title says otherwise.
     *
     * "Intersport Gift Card 20 EUR - Intersport Key - SLOVENIA" arrives as ROW, and
     * was reaching the shop with a Worldwide badge on it. That is somebody buying a
     * card they cannot redeem.
     */
    public function test_a_worldwide_claim_gives_way_to_a_country_in_the_title(): void
    {
        $walked = $this->walk([$this->product([
            'name'   => 'Intersport Gift Card 20 EUR - Intersport Key - SLOVENIA',
            'region' => ['code' => 'ROW'],
        ])]);

        $this->assertSame('SI', $walked[0]->region);
    }

    /** A stated country is the better source and is never second-guessed. */
    public function test_a_stated_country_is_not_overridden_by_the_title(): void
    {
        $walked = $this->walk([$this->product([
            'name'   => 'Some Gift Card 20 EUR - Brand Key - GLOBAL',
            'region' => ['code' => 'turkey'],
        ])]);

        $this->assertSame('TR', $walked[0]->region);
    }

    /** A title that names no country leaves the supplier's answer alone. */
    public function test_a_title_without_a_country_changes_nothing(): void
    {
        $walked = $this->walk([$this->product([
            'name'   => 'Counter-Strike 2 - Steam Key - PC',
            'region' => ['code' => 'global'],
        ])]);

        $this->assertTrue(
            \App\Services\Catalog\Regions::isWorldwide($walked[0]->region),
            'Worldwide stays worldwide when nothing contradicts it'
        );
    }

    // ------------------------------------------------- the shapes Keybin sends

    /**
     * System requirements arrive as a nested object, not as lines of text.
     *
     * Reading them as a list of strings threw out of the catalogue generator, which
     * ended the walk at the first product carrying a spec. That is what left every
     * one of 7,424 game keys with no description and no artwork.
     */
    public function test_system_requirements_are_read_from_the_nested_shape(): void
    {
        $walked = $this->walk([$this->product(['requirements' => [
            'minimal' => [
                'reqprocessor' => 'Intel Core 2 Quad Q6600',
                'reqgraphics'  => 'NVIDIA 9800 GT 1GB',
                'reqmemory'    => '4 GB RAM',
                'reqdiskspace' => '72 GB available space',
                'reqsystem'    => 'Windows 10 64 Bit',
                'reqother'     => '',
            ],
            'recommended' => [
                'reqprocessor' => 'Intel Core i5 3470',
                'reqgraphics'  => '', 'reqmemory' => '', 'reqdiskspace' => '',
                'reqsystem'    => '', 'reqother' => '',
            ],
        ]])]);

        $this->assertCount(1, $walked);

        $text = $walked[0]->requirements;

        $this->assertStringContainsString('Minimum', $text);
        $this->assertStringContainsString('Processor: Intel Core 2 Quad Q6600', $text);
        $this->assertStringContainsString('Memory: 4 GB RAM', $text);
        $this->assertStringContainsString('Recommended', $text);
        $this->assertStringNotContainsString('Also needed:', $text, 'A blank field is left out rather than printed empty');
    }

    /** Most products send the object with every field blank. */
    public function test_a_requirements_object_with_nothing_in_it_reads_as_nothing(): void
    {
        $walked = $this->walk([$this->product(['requirements' => [
            'minimal'     => ['reqprocessor' => '', 'reqgraphics' => '', 'reqmemory' => ''],
            'recommended' => ['reqprocessor' => '', 'reqgraphics' => '', 'reqmemory' => ''],
        ]])]);

        $this->assertNull($walked[0]->requirements);
    }

    /**
     * What Keybin files under "restrictions" is age guidance, and the thing a buyer
     * actually needs to see is in a different field.
     */
    public function test_the_purchase_notice_is_kept_and_the_content_flags_are_labelled(): void
    {
        $walked = $this->walk([$this->product([
            'restrictionsNotice' => 'This is a PRE-ORDER, the key is delivered on release.',
            'restrictions'       => [
                'pegi_violence' => true, 'pegi_online' => true,
                'pegi_drugs'    => false, 'pegi_sex'   => false,
            ],
        ])]);

        $text = $walked[0]->restrictions;

        $this->assertStringContainsString('PRE-ORDER', $text);
        $this->assertStringContainsString('Content advice: violence, online play.', $text);
        $this->assertStringNotContainsString('drugs', $text);
    }

    /** One unreadable product must not end the walk. */
    public function test_a_product_that_cannot_be_read_is_skipped_and_the_rest_import(): void
    {
        $walked = $this->walk([
            $this->product(['id' => 'first']),
            // A shape nothing expects. Whatever it breaks, it breaks alone.
            $this->product(['id' => 'broken', 'platform' => ['name' => ['unexpected']]]),
            $this->product(['id' => 'third', 'listings' => [$this->listing(['id' => 'listing-3'])]]),
        ]);

        $this->assertCount(2, $walked, 'The walk continues past the product it could not read');
    }

    // ---------------------------------------------------- merchant quality

    /** The client's headline rule. */
    public function test_a_merchant_below_the_rating_threshold_is_rejected(): void
    {
        $listing = $this->listing();
        $listing['merchant']['rating']['rating'] = 4.4;

        $this->assertFalse($this->connector()->listingQualifies($listing));
    }

    public function test_a_merchant_at_the_threshold_is_accepted(): void
    {
        $listing = $this->listing();
        $listing['merchant']['rating']['rating'] = 4.5;

        $this->assertTrue($this->connector()->listingQualifies($listing));
    }

    /**
     * Rating alone is not enough. A five-star merchant with four completed orders
     * has not been tested by anything.
     */
    public function test_a_five_star_merchant_with_almost_no_orders_is_rejected(): void
    {
        $listing = $this->listing();
        $listing['merchant']['rating'] = ['rating' => 5, 'numberOfOrders' => 4, 'badKeysPercentage' => 0];

        $this->assertFalse($this->connector()->listingQualifies($listing));
    }

    /** Bad keys are the thing the rating filter actually exists to prevent. */
    public function test_a_merchant_shipping_bad_keys_is_rejected(): void
    {
        $listing = $this->listing();
        $listing['merchant']['rating']['badKeysPercentage'] = 5;

        $this->assertFalse($this->connector()->listingQualifies($listing));
    }

    // ------------------------------------------------------ stock and state

    public function test_an_inactive_listing_is_rejected(): void
    {
        $this->assertFalse($this->connector()->listingQualifies($this->listing(['isActive' => false])));
    }

    /**
     * Declared stock is what the merchant claims. Active stock is what Keybin can
     * actually deliver, and only the second fulfils an order.
     */
    public function test_declared_stock_without_active_stock_is_rejected(): void
    {
        $this->assertFalse($this->connector()->listingQualifies(
            $this->listing(['activeStock' => 0, 'declaredStock' => 99])
        ));
    }

    public function test_a_merchant_that_cannot_deliver_is_rejected(): void
    {
        $this->assertFalse($this->connector()->listingQualifies($this->listing(['canDeliver' => false])));
    }

    // ------------------------------------------------------------ products

    /**
     * Unreleased titles are imported now, and flagged rather than dropped.
     *
     * They used to be excluded here, which was right for the marketplaces and made
     * pre-orders impossible: a title thrown away at import cannot be reserved. The
     * marketplace rule is unchanged, it just lives where it belongs —
     * SyncProductToG2GJob refuses to list anything flagged as a pre-order, so a G2G
     * buyer still never sees a key that does not exist yet.
     */
    public function test_an_unreleased_product_is_imported_and_flagged_as_a_preorder(): void
    {
        $this->assertTrue($this->connector()->productQualifies($this->product(['isReleased' => false])));
    }

    public function test_a_released_key_is_included(): void
    {
        $this->assertTrue($this->connector()->productQualifies($this->product()));
    }

    // ---------------------------------------------------------- one per product

    /**
     * The duplicate problem the client raised. Sixty merchants selling one title
     * must become one row, not sixty competing with each other.
     */
    public function test_only_one_listing_is_taken_per_product(): void
    {
        $product = $this->product(['listings' => [
            $this->listing(['id' => 'a', 'price' => ['price' => 20.0, 'currency' => 'EUR']]),
            $this->listing(['id' => 'b', 'price' => ['price' => 14.0, 'currency' => 'EUR']]),
            $this->listing(['id' => 'c', 'price' => ['price' => 17.0, 'currency' => 'EUR']]),
        ]]);

        Http::fake([self::API.'/v1/products*' => Http::response(['total' => 1, 'data' => [$product]], 200)]);

        $products = iterator_to_array($this->connector()->getCatalog());

        $this->assertCount(1, $products, 'Three merchants, one row');
        $this->assertSame('b', $products[0]->supplierSku, 'The cheapest qualifying listing wins');
        $this->assertSame(14.0, $products[0]->costPrice);
    }

    /** Poor merchants are skipped even when they are cheapest. */
    public function test_a_cheaper_listing_from_a_poor_merchant_is_not_chosen(): void
    {
        $cheapBad = $this->listing(['id' => 'cheap', 'price' => ['price' => 5.0, 'currency' => 'EUR']]);
        $cheapBad['merchant']['rating']['rating'] = 3.0;

        $product = $this->product(['listings' => [
            $cheapBad,
            $this->listing(['id' => 'good', 'price' => ['price' => 18.0, 'currency' => 'EUR']]),
        ]]);

        Http::fake([self::API.'/v1/products*' => Http::response(['total' => 1, 'data' => [$product]], 200)]);

        $products = iterator_to_array($this->connector()->getCatalog());

        $this->assertSame('good', $products[0]->supplierSku, 'Price never beats the quality bar');
    }

    /** A product where nobody qualifies is left out entirely. */
    public function test_a_product_with_no_qualifying_listing_is_skipped(): void
    {
        $product = $this->product(['listings' => [$this->listing(['activeStock' => 0])]]);

        Http::fake([self::API.'/v1/products*' => Http::response(['total' => 1, 'data' => [$product]], 200)]);

        $this->assertSame([], iterator_to_array($this->connector()->getCatalog()));
    }

    /**
     * tierPrice is our negotiated rate. Taking the headline price when a tier
     * exists would overstate the cost of the whole catalogue.
     */
    public function test_the_negotiated_tier_price_is_used_as_the_cost(): void
    {
        Http::fake([self::API.'/v1/products*' => Http::response(['total' => 1, 'data' => [$this->product()]], 200)]);

        $this->assertSame(15.5, iterator_to_array($this->connector()->getCatalog())[0]->costPrice);
    }

    /**
     * Keybin refuses a page larger than fifty with a 400, which failed the entire
     * sync the first time it ran with a default of a hundred.
     */
    public function test_the_page_size_is_capped_to_what_keybin_accepts(): void
    {
        Http::fake([self::API.'/v1/products*' => Http::response(['total' => 1, 'data' => [$this->product()]], 200)]);

        iterator_to_array($this->connector()->getCatalog(['limit' => 500]));

        Http::assertSent(function ($request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return (int) ($query['take'] ?? 0) <= 50;
        });
    }

    // -------------------------------------------------------- money safety

    public function test_place_order_is_blocked_by_the_live_api_guard(): void
    {
        config(['services.live_guard.supplier_orders' => false]);
        Http::fake(['*' => Http::response([], 200)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/live supplier orders are disabled/');

        $this->connector()->placeOrder('listing-1', 1, 'G2G-1', ['unit_price' => 15.5]);
    }

    public function test_place_order_is_never_retried(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('timed out');
        });

        $result = $this->connector()->placeOrder('listing-1', 1, 'G2G-2', ['unit_price' => 15.5]);

        $this->assertSame(1, $attempts);
        $this->assertTrue($result->needsReconciliation());
    }

    /**
     * Keybin is a live marketplace and a merchant can move a price between the
     * catalogue sync and the purchase. Buying without a ceiling accepts whatever it
     * has become.
     */
    public function test_a_purchase_without_a_price_is_refused(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        Http::fake(['*' => Http::response([], 200)]);

        $result = $this->connector()->placeOrder('listing-1', 1, 'G2G-3');

        $this->assertSame(SupplierOrderResult::STATUS_FAILED, $result->status);
        Http::assertNothingSent();
    }

    public function test_a_price_ceiling_is_sent_with_every_purchase(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        Http::fake([self::API.'/v1/orders' => Http::response(['id' => 'ORD-1', 'status' => 'completed'], 200)]);

        $this->connector()->placeOrder('listing-1', 1, 'G2G-4', ['unit_price' => 15.5]);

        Http::assertSent(fn ($r) => isset($r->data()['items'][0]['maxPrice'])
            && $r->data()['items'][0]['maxPrice'] >= 15.5);
    }

    /** An accepted order is not a delivered one. */
    public function test_an_order_still_processing_is_unknown_not_success(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        Http::fake([self::API.'/v1/orders' => Http::response(['id' => 'ORD-2', 'status' => 'processing'], 200)]);

        $result = $this->connector()->placeOrder('listing-1', 1, 'G2G-5', ['unit_price' => 15.5]);

        $this->assertSame(SupplierOrderResult::STATUS_UNKNOWN, $result->status);
        $this->assertTrue($result->needsReconciliation());
    }

    /** The marketplace order reference travels so an unknown result is reconcilable. */
    public function test_the_order_reference_is_sent_as_the_custom_reference(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        Http::fake([self::API.'/v1/orders' => Http::response([
            'id' => 'ORD-3', 'status' => 'completed',
            'keys' => [['keys' => [['key' => 'ABCD-EFGH']]]],
        ], 200)]);

        $result = $this->connector()->placeOrder('listing-1', 1, 'G2G-6', ['unit_price' => 15.5]);

        $this->assertTrue($result->successful());
        $this->assertSame(['ABCD-EFGH'], $result->deliveredValues());
        Http::assertSent(fn ($r) => ($r->data()['customReference'] ?? null) === 'G2G-6');
    }

    // ------------------------------------------------------------ delivery

    public function test_text_keys_are_delivered_as_codes(): void
    {
        $deliveries = KeybinConnector::extractDeliveries([
            'keys' => [['keys' => [['key' => 'AAAA-BBBB'], ['key' => 'CCCC-DDDD']]]],
        ]);

        $this->assertCount(2, $deliveries);
        $this->assertSame(DeliveredItem::TYPE_TEXT_CODE, $deliveries[0]->type);
    }

    /**
     * An image key sits behind a link needing our credentials, so it must not be
     * handed to a buyer as a redemption URL that will not open for them.
     */
    public function test_an_image_key_is_flagged_for_manual_delivery(): void
    {
        $deliveries = KeybinConnector::extractDeliveries([
            'keys' => [['keys' => [['image' => 'https://api.keybin.net/v1/keys/images/abc']]]],
        ]);

        $this->assertCount(1, $deliveries);
        $this->assertTrue($deliveries[0]->meta['needs_manual_delivery']);
        $this->assertNotSame(DeliveredItem::TYPE_REDEMPTION_URL, $deliveries[0]->type);
    }

    // ------------------------------------------------------------ invoices

    /** Test orders never draw on the wallet, so they are not costs. */
    public function test_test_orders_are_excluded_from_invoices(): void
    {
        Http::fake([self::API.'/v1/orders*' => Http::response(['data' => [
            ['id' => 'T-1', 'status' => 'test', 'total' => 5, 'currency' => 'EUR', 'createdAt' => now()->toIso8601String()],
            ['id' => 'R-1', 'status' => 'completed', 'total' => 15.5, 'currency' => 'EUR', 'createdAt' => now()->toIso8601String()],
        ]], 200)]);

        $invoices = $this->connector()->getInvoices(now()->subDay(), now()->addDay());

        $this->assertCount(1, $invoices);
        $this->assertSame('R-1', $invoices[0]->invoiceId);
    }

    public function test_a_read_failure_returns_empty_rather_than_throwing(): void
    {
        Http::fake(fn () => throw new ConnectionException('cloudflare'));

        $this->assertSame([], $this->connector()->checkBalance());
    }

    // ------------------------------------------------------- face value (denomination merge)

    /**
     * Keybin's API states no structured denomination at all -- confirmed live to
     * merge every fixed-amount card of the same brand/region onto one product row
     * (Product::keyFor() falls back to the literal 'VAR' identity slot for a null
     * face value), so least-cost routing could pick a $10 card's offer for a
     * listing named and sold as $50. Reading a clearly-stated amount out of the
     * title is what stops that, for any brand -- nothing here names one.
     */
    public function test_a_denomination_stated_in_the_title_is_read_as_the_face_value(): void
    {
        $products = $this->walk([
            $this->product(['id' => 'p1', 'name' => 'Steam Gift Card 50 USD - Steam Key - United States']),
        ]);

        $this->assertSame(50.0, $products[0]->faceValue);
        $this->assertSame('USD', $products[0]->faceValueCurrency);
    }

    /** The code can come before the amount too -- "Gift Card EUR 25". */
    public function test_a_denomination_with_the_currency_code_first_is_also_read(): void
    {
        $products = $this->walk([
            $this->product(['id' => 'p1', 'name' => 'Xbox Live Gift Card EUR 25 - Europe']),
        ]);

        $this->assertSame(25.0, $products[0]->faceValue);
        $this->assertSame('EUR', $products[0]->faceValueCurrency);
    }

    /** A currency symbol directly against the number is read the same way as a spelled-out code. */
    public function test_a_currency_symbol_against_the_amount_is_read(): void
    {
        $products = $this->walk([
            $this->product(['id' => 'p1', 'name' => 'PlayStation Network Gift Card £20 - PSN United Kingdom']),
        ]);

        $this->assertSame(20.0, $products[0]->faceValue);
        $this->assertSame('GBP', $products[0]->faceValueCurrency);
    }

    /**
     * A title with no clear amount must stay null, exactly as before -- this is
     * the ordinary shape for a plain game key, and nothing here may guess one.
     */
    public function test_a_title_with_no_stated_amount_leaves_the_face_value_null(): void
    {
        $products = $this->walk([
            $this->product(['id' => 'p1', 'name' => 'DOOM Steam Key GLOBAL']),
        ]);

        $this->assertNull($products[0]->faceValue);
        $this->assertNull($products[0]->faceValueCurrency);
    }

    /** A subscription length ("3 Months") is not a currency and must not be misread as one. */
    public function test_a_non_currency_number_in_the_title_is_not_mistaken_for_a_face_value(): void
    {
        $products = $this->walk([
            $this->product(['id' => 'p1', 'name' => 'Xbox Live GOLD Subscription Card 3 Months Xbox Live GLOBAL']),
        ]);

        $this->assertNull($products[0]->faceValue);
        $this->assertNull($products[0]->faceValueCurrency);
    }

    // --------------------------------------------- environment vs. test products

    /**
     * Keybin has exactly one environment and no sandbox host -- that is a
     * verified, structural fact, true regardless of whether any test product
     * ids happen to be configured. Configuring none, some, or changing them at
     * runtime must never change this answer.
     */
    public function test_it_is_never_reported_as_a_sandbox_regardless_of_test_product_configuration(): void
    {
        config(['services.keybin.test_product_ids' => []]);
        $this->assertFalse($this->connector()->isSandbox());

        config(['services.keybin.test_product_ids' => ['11000000300', '10000048369']]);
        $this->assertFalse($this->connector()->isSandbox(), 'Configuring test products must not make this read as a sandbox');
    }

    /** testProductIds() is its own, separate figure -- not folded into isSandbox(). */
    public function test_test_product_ids_are_read_independently_of_sandbox_status(): void
    {
        config(['services.keybin.test_product_ids' => ['11000000300', ' 10000048369 ', '']]);

        $this->assertSame(['11000000300', '10000048369'], array_values($this->connector()->testProductIds()));
        $this->assertFalse($this->connector()->isSandbox());
    }

    /** A real wallet balance is never sandbox money, since there is no sandbox account to draw it from. */
    public function test_check_balance_never_reports_a_sandbox_balance(): void
    {
        Http::fake([
            self::API.'/v1/account/balance' => Http::response(['balance' => 50.0, 'currency' => 'EUR']),
        ]);

        $balances = $this->connector()->checkBalance();

        $this->assertCount(1, $balances);
        $this->assertFalse($balances[0]->sandbox);
    }
}
