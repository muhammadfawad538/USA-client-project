<?php

namespace Tests\Feature;

use App\Services\Suppliers\Connectors\ZenditConnector;
use App\Services\Suppliers\Data\DeliveredItem;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Exceptions\SupplierNotConfiguredException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Zendit — gift cards, top-ups and eSIM.
 *
 * Every outbound call is faked; Http::preventStrayRequests() turns any real request
 * into a failure, so these can never reach the sandbox or anything else.
 *
 * The recurring theme is minor units. Every monetary value Zendit returns is an
 * integer with its divisor beside it, so a balance of 100000 is $1,000.00. Reading
 * the raw figure would overstate every cost by 100x, and it would look plausible.
 */
class ZenditConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.zendit.io/v1';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();

        config([
            'services.zendit.api_key'  => 'sand_test-key',
            'services.zendit.base_url' => self::API,
        ]);
    }

    private function connector(): ZenditConnector
    {
        return new ZenditConnector();
    }

    /** A voucher offer shaped like the real API returns. */
    private function offer(array $overrides = []): array
    {
        return array_merge([
            'enabled'      => true,
            'offerId'      => '1-800-BASKETS_US_001_EGIFT',
            'country'      => 'US',
            'regions'      => ['North America'],
            'brand'        => '1800Basket',
            'brandName'    => '1-800-Baskets',
            'productType'  => 'VOUCHER',
            'subTypes'     => ['General Merchandise'],
            'priceType'    => 'FIXED',
            'deliveryType' => 'redemptionURL',
            'price'        => ['currency' => 'USD', 'currencyDivisor' => 100, 'fixed' => 1000],
            'cost'         => ['currency' => 'USD', 'currencyDivisor' => 100, 'fixed' => 950, 'discount' => 0.05],
        ], $overrides);
    }

    // ------------------------------------------------------------- money

    /**
     * The headline risk. A wallet holding $1,000 must not read as $100,000, or every
     * balance check passes and orders are attempted against money that isn't there.
     */
    public function test_the_balance_is_converted_out_of_minor_units(): void
    {
        Http::fake([self::API.'/balance' => Http::response([
            'currency' => 'USD', 'currencyDivisor' => 100, 'availableBalance' => 100000,
        ], 200)]);

        $balances = $this->connector()->checkBalance();

        $this->assertCount(1, $balances);
        $this->assertSame(1000.0, $balances[0]->amount, '100000 minor units is 1,000.00');
        $this->assertSame('USD', $balances[0]->currency);
    }

    /** A divisor other than 100 is respected rather than assumed. */
    public function test_a_non_standard_divisor_is_respected(): void
    {
        Http::fake([self::API.'/balance' => Http::response([
            'currency' => 'JPY', 'currencyDivisor' => 1, 'availableBalance' => 5000,
        ], 200)]);

        $this->assertSame(5000.0, $this->connector()->checkBalance()[0]->amount);
    }

    /** A zero divisor must not divide by zero and take the sync down. */
    public function test_a_zero_divisor_does_not_break_the_conversion(): void
    {
        Http::fake([self::API.'/balance' => Http::response([
            'currency' => 'USD', 'currencyDivisor' => 0, 'availableBalance' => 250,
        ], 200)]);

        $this->assertSame(250.0, $this->connector()->checkBalance()[0]->amount);
    }

    // ----------------------------------------------------------- catalogue

    /**
     * Cost is what we pay, price is the face value. Reading price as the cost would
     * wipe out the margin on every product in the catalogue.
     */
    public function test_cost_and_face_value_are_kept_apart(): void
    {
        Http::fake([self::API.'/vouchers/offers*' => Http::response([
            'total' => 1, 'limit' => 200, 'offset' => 0, 'list' => [$this->offer()],
        ], 200)]);

        $products = iterator_to_array($this->connector()->getCatalog());

        $this->assertCount(1, $products);
        $this->assertSame(9.5, $products[0]->costPrice, 'cost.fixed 950 is 9.50');
        $this->assertSame(10.0, $products[0]->faceValue, 'price.fixed 1000 is 10.00');
        $this->assertSame('USD', $products[0]->currency);
        $this->assertSame('1-800-BASKETS_US_001_EGIFT', $products[0]->supplierSku);
    }

    /**
     * The ADIDAS_AT_001 defect: the current API reports face value as `send`,
     * not `sendBenefits` (an older field name of the same concept) -- the
     * connector fell back to `price` whenever `send` was present but
     * `sendBenefits` was not, so the storefront showed 6.50 USD (the generic
     * list price) instead of the real 5.00 EUR benefit, a different amount in
     * a different currency entirely. `send` must now win over both.
     */
    public function test_send_is_preferred_over_price_for_the_face_value(): void
    {
        Http::fake([self::API.'/vouchers/offers*' => Http::response([
            'total' => 1, 'limit' => 200, 'offset' => 0, 'list' => [$this->offer([
                'offerId' => 'ADIDAS_AT_001',
                'send'    => ['currency' => 'EUR', 'currencyDivisor' => 100, 'fixed' => 500],
                'price'   => ['currency' => 'USD', 'currencyDivisor' => 100, 'fixed' => 650],
                'cost'    => ['currency' => 'USD', 'currencyDivisor' => 100, 'fixed' => 590],
            ])],
        ], 200)]);

        $products = iterator_to_array($this->connector()->getCatalog());

        $this->assertCount(1, $products);
        $this->assertSame(5.0, $products[0]->faceValue, 'send.fixed 500 is 5.00 EUR, not price\'s 6.50 USD');
        $this->assertSame('EUR', $products[0]->faceValueCurrency);
        $this->assertSame(5.9, $products[0]->costPrice, 'cost is untouched by this fix: cost.fixed 590 is 5.90');
        $this->assertSame('USD', $products[0]->currency, 'cost currency is untouched: still USD, not the face value\'s EUR');
    }

    /** `sendBenefits` still wins over `price` when an offer has no `send` at all -- the prior fallback order is preserved below it. */
    public function test_sendbenefits_still_wins_over_price_when_send_is_absent(): void
    {
        Http::fake([self::API.'/vouchers/offers*' => Http::response([
            'total' => 1, 'limit' => 200, 'offset' => 0, 'list' => [$this->offer([
                'sendBenefits' => ['currency' => 'EUR', 'currencyDivisor' => 100, 'fixed' => 500],
                'price'        => ['currency' => 'USD', 'currencyDivisor' => 100, 'fixed' => 650],
            ])],
        ], 200)]);

        $products = iterator_to_array($this->connector()->getCatalog());

        $this->assertSame(5.0, $products[0]->faceValue);
        $this->assertSame('EUR', $products[0]->faceValueCurrency);
    }

    /** Zendit rejects a list call without both pagination parameters. */
    public function test_the_catalogue_always_sends_the_required_pagination(): void
    {
        Http::fake([self::API.'/vouchers/offers*' => Http::response([
            'total' => 1, 'limit' => 200, 'offset' => 0, 'list' => [$this->offer()],
        ], 200)]);

        iterator_to_array($this->connector()->getCatalog());

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '_limit=')
                && str_contains($request->url(), '_offset=');
        });
    }

    /** An offer Zendit has switched off is not in stock. */
    public function test_a_disabled_offer_is_out_of_stock(): void
    {
        Http::fake([self::API.'/vouchers/offers*' => Http::response([
            'total' => 1, 'limit' => 200, 'offset' => 0,
            'list'  => [$this->offer(['enabled' => false])],
        ], 200)]);

        $this->assertFalse(iterator_to_array($this->connector()->getCatalog())[0]->inStock);
    }

    public function test_an_empty_catalogue_page_ends_the_walk(): void
    {
        Http::fake([self::API.'/vouchers/offers*' => Http::response([
            'total' => 0, 'limit' => 200, 'offset' => 0, 'list' => [],
        ], 200)]);

        $this->assertSame([], iterator_to_array($this->connector()->getCatalog()));
    }

    // ------------------------------------------------------ delivery types

    /** Zendit states its delivery type, so it is taken rather than guessed. */
    public function test_a_redemption_url_delivery_is_typed_from_zendits_own_field(): void
    {
        $deliveries = ZenditConnector::extractDeliveries([
            'deliveryType'  => 'redemptionURL',
            'redemptionUrl' => 'https://redeem.example.com/claim/abc',
        ]);

        $this->assertCount(1, $deliveries);
        $this->assertSame(DeliveredItem::TYPE_REDEMPTION_URL, $deliveries[0]->type);
    }

    public function test_a_voucher_delivery_is_a_text_code(): void
    {
        $deliveries = ZenditConnector::extractDeliveries([
            'deliveryType' => 'voucher',
            'code'         => 'ABCD-1234',
        ]);

        $this->assertSame(DeliveredItem::TYPE_TEXT_CODE, $deliveries[0]->type);
        $this->assertSame('ABCD-1234', $deliveries[0]->value);
    }

    /** A pin-voucher cannot be redeemed without both halves, so the PIN travels with it. */
    public function test_a_pin_voucher_keeps_its_pin(): void
    {
        $deliveries = ZenditConnector::extractDeliveries([
            'deliveryType' => 'pin-voucher',
            'code'         => 'ABCD-1234',
            'pin'          => '9999',
        ]);

        $this->assertSame(DeliveredItem::TYPE_TEXT_CODE, $deliveries[0]->type);
        $this->assertSame('9999', $deliveries[0]->meta['pin']);
    }

    /** A type Zendit adds later falls back to inference rather than being stored raw. */
    public function test_an_unknown_delivery_type_falls_back_to_inference(): void
    {
        $deliveries = ZenditConnector::extractDeliveries([
            'deliveryType' => 'something-they-invent-later',
            'code'         => 'https://redeem.example.com/claim/xyz',
        ]);

        $this->assertSame(DeliveredItem::TYPE_REDEMPTION_URL, $deliveries[0]->type);
    }

    public function test_a_transaction_with_nothing_delivered_yields_nothing(): void
    {
        $this->assertSame([], ZenditConnector::extractDeliveries(['status' => 'PENDING']));
    }

    // -------------------------------------------------------- money safety

    /** Purchases are blocked unless the live-order guard is explicitly open. */
    public function test_place_order_is_blocked_by_the_live_api_guard(): void
    {
        config(['services.live_guard.supplier_orders' => false]);
        Http::fake(['*' => Http::response([], 200)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/live supplier orders are disabled/');

        $this->connector()->placeOrder('OFFER-1', 1, 'G2G-1');
    }

    public function test_an_unconfigured_connector_does_not_call_out(): void
    {
        config(['services.zendit.api_key' => null]);

        $this->expectException(SupplierNotConfiguredException::class);

        $this->connector()->checkBalance();
    }

    /** A purchase is never retried: a repeat is how the original double-spend happened. */
    public function test_place_order_is_never_retried(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('timed out');
        });

        $result = $this->connector()->placeOrder('OFFER-1', 1, 'G2G-2');

        $this->assertSame(1, $attempts, 'A purchase must be attempted exactly once');
        $this->assertTrue($result->needsReconciliation());
        $this->assertSame(SupplierOrderResult::STATUS_UNKNOWN, $result->status);
    }

    /**
     * Zendit accepting a transaction is not the same as delivering it. Treating
     * "in progress" as success marks the order fulfilled and leaves the customer
     * with nothing.
     */
    public function test_an_unfinished_transaction_is_unknown_not_success(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake([self::API.'/vouchers/purchases' => Http::response([
            'transactionId' => 'TX-1', 'status' => 'IN_PROGRESS',
        ], 200)]);

        $result = $this->connector()->placeOrder('OFFER-1', 1, 'G2G-3');

        $this->assertSame(SupplierOrderResult::STATUS_UNKNOWN, $result->status);
        $this->assertTrue($result->needsReconciliation());
    }

    /** Zendit sells one voucher per transaction, so a larger quantity is refused. */
    public function test_a_multi_quantity_order_is_refused_rather_than_under_delivered(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        Http::fake(['*' => Http::response([], 200)]);

        $result = $this->connector()->placeOrder('OFFER-1', 3, 'G2G-4');

        $this->assertSame(SupplierOrderResult::STATUS_FAILED, $result->status);
        Http::assertNothingSent();
    }

    /** The marketplace order reference is passed through as Zendit's transactionId. */
    public function test_the_order_reference_is_sent_as_the_idempotency_key(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake([self::API.'/vouchers/purchases' => Http::response([
            'transactionId' => 'G2G-5', 'status' => 'DONE',
            'deliveryType'  => 'voucher', 'code' => 'CODE-1',
            'cost'          => ['currency' => 'USD', 'currencyDivisor' => 100, 'fixed' => 950],
        ], 200)]);

        $result = $this->connector()->placeOrder('OFFER-1', 1, 'G2G-5');

        $this->assertTrue($result->successful());
        $this->assertSame(['CODE-1'], $result->deliveredValues());
        $this->assertSame(9.5, $result->chargedAmount, 'The charge is converted out of minor units too');
        $this->assertSame('USD', $result->chargedCurrency);

        Http::assertSent(fn ($request) => ($request->data()['transactionId'] ?? null) === 'G2G-5');
    }

    /** A supplier that answers and declines did not spend anything. */
    public function test_a_rejected_order_is_failed_not_unknown(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake([self::API.'/vouchers/purchases' => Http::response(['message' => 'out of stock'], 400)]);

        $result = $this->connector()->placeOrder('OFFER-1', 1, 'G2G-6');

        $this->assertSame(SupplierOrderResult::STATUS_FAILED, $result->status);
        $this->assertFalse($result->needsReconciliation());
        $this->assertSame('out of stock', $result->error);
    }

    // -------------------------------------------------- all three product lines

    /**
     * The client's scope is gift cards, mobile top-ups and eSIM, not gift cards
     * alone. Each sits on its own path, so syncing only vouchers silently delivered
     * a third of what was asked for.
     */
    public function test_the_catalogue_covers_gift_cards_topups_and_esim(): void
    {
        Http::fake([
            self::API.'/vouchers/offers*' => Http::response(['total' => 1, 'list' => [$this->offer(['offerId' => 'V-1'])]], 200),
            self::API.'/topups/offers*'   => Http::response(['total' => 1, 'list' => [$this->offer(['offerId' => 'T-1', 'productType' => 'TOPUP'])]], 200),
            self::API.'/esim/offers*'     => Http::response(['total' => 1, 'list' => [$this->offer(['offerId' => 'E-1', 'productType' => 'ESIM'])]], 200),
        ]);

        $products = iterator_to_array($this->connector()->getCatalog());

        $this->assertEqualsCanonicalizing(
            ['V-1', 'T-1', 'E-1'],
            array_map(fn ($p) => $p->supplierSku, $products)
        );
    }

    /** Each line is labelled, so the storefront and reports can tell them apart. */
    public function test_each_line_carries_its_own_product_type(): void
    {
        Http::fake([
            self::API.'/vouchers/offers*' => Http::response(['total' => 1, 'list' => [$this->offer()]], 200),
            self::API.'/topups/offers*'   => Http::response(['total' => 1, 'list' => [$this->offer(['productType' => 'TOPUP'])]], 200),
            self::API.'/esim/offers*'     => Http::response(['total' => 1, 'list' => [$this->offer(['productType' => 'ESIM'])]], 200),
        ]);

        $types = array_map(fn ($p) => $p->productType, iterator_to_array($this->connector()->getCatalog()));

        $this->assertEqualsCanonicalizing(['Gift Card', 'Mobile Top-Up', 'eSIM'], $types);
    }

    /** Lines can be turned off in config without touching code. */
    public function test_config_can_limit_which_lines_are_synced(): void
    {
        config(['services.zendit.allowed_categories' => ['gift_cards']]);

        Http::fake([self::API.'/vouchers/offers*' => Http::response(['total' => 1, 'list' => [$this->offer()]], 200)]);

        $products = iterator_to_array($this->connector()->getCatalog());

        $this->assertCount(1, $products);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/topups/'));
    }

    /**
     * A typo in config must not quietly switch the whole supplier off. Syncing
     * nothing looks exactly like a supplier with an empty catalogue.
     */
    public function test_an_unrecognised_config_value_does_not_disable_everything(): void
    {
        config(['services.zendit.allowed_categories' => ['not-a-real-line']]);

        Http::fake([
            self::API.'/vouchers/offers*' => Http::response(['total' => 1, 'list' => [$this->offer()]], 200),
            self::API.'/topups/offers*'   => Http::response(['total' => 0, 'list' => []], 200),
            self::API.'/esim/offers*'     => Http::response(['total' => 0, 'list' => []], 200),
        ]);

        $this->assertCount(1, iterator_to_array($this->connector()->getCatalog()));
    }

    /**
     * Each line buys on its own endpoint. Posting a top-up to the voucher endpoint
     * is rejected, so a silent default would turn our own mistake into what looks
     * like a supplier failure.
     */
    public function test_a_purchase_goes_to_the_endpoint_for_its_product_line(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        foreach ([
            ['Gift Card', 'vouchers'],
            ['Mobile Top-Up', 'topups'],
            ['eSIM', 'esim'],
        ] as [$type, $path]) {
            Http::fake([self::API.'/'.$path.'/purchases' => Http::response([
                'transactionId' => 'TX', 'status' => 'DONE', 'deliveryType' => 'voucher', 'code' => 'C-1',
            ], 200)]);

            $result = $this->connector()->placeOrder('OFFER-1', 1, 'G2G-'.$path, ['product_type' => $type]);

            $this->assertTrue($result->successful(), $type.' should buy on /'.$path.'/purchases');
        }
    }

    /** With no type stated it buys a voucher, which is the common case. */
    public function test_a_purchase_defaults_to_the_voucher_endpoint(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake([self::API.'/vouchers/purchases' => Http::response([
            'transactionId' => 'TX', 'status' => 'DONE', 'deliveryType' => 'voucher', 'code' => 'C-1',
        ], 200)]);

        $this->assertTrue($this->connector()->placeOrder('OFFER-1', 1, 'G2G-D')->successful());
    }

    // ------------------------------------------------------------- sandbox

    /**
     * Read from the key, not a config flag. The key is the only thing that decides
     * which wallet gets charged, so a flag claiming "testing" beside a production
     * key would be a lie that costs real money.
     */
    public function test_the_environment_is_read_from_the_key_not_a_flag(): void
    {
        config(['services.zendit.api_key' => 'sand_abc', 'services.zendit.testing_mode' => false]);
        $this->assertTrue($this->connector()->isSandbox());

        config(['services.zendit.api_key' => 'prod_abc', 'services.zendit.testing_mode' => true]);
        $this->assertFalse($this->connector()->isSandbox(), 'A production key is production whatever the flag says');
    }

    // ------------------------------------------------------------ invoices

    /**
     * A wallet top-up is money in, not a cost. It used to be discarded
     * outright here; it is now reported alongside ordinary invoices, flagged
     * isWalletTopUp, so the caller (SupplierInvoicePuller) can record it as
     * its own Invoice type instead of either dropping it or misrecording it
     * as a supplier purchase.
     */
    public function test_wallet_top_ups_are_flagged_separately_not_discarded(): void
    {
        Http::fake([self::API.'/transactions*' => Http::response(['list' => [
            [
                'transactionId' => 'TX-CREDIT', 'type' => 'CREDIT', 'status' => 'DONE',
                'productType' => 'WALLET_RECHARGE', 'amount' => 100000,
                'currency' => 'USD', 'currencyDivisor' => 100,
                'createdAt' => now()->toIso8601String(),
            ],
            [
                'transactionId' => 'TX-DEBIT', 'type' => 'DEBIT', 'status' => 'DONE',
                'productType' => 'VOUCHER', 'amount' => 950,
                'currency' => 'USD', 'currencyDivisor' => 100,
                'createdAt' => now()->toIso8601String(),
            ],
        ]], 200)]);

        $invoices = $this->connector()->getInvoices(now()->subDay(), now()->addDay());

        $this->assertCount(2, $invoices);

        $credit = collect($invoices)->firstWhere('invoiceId', 'TX-CREDIT');
        $debit = collect($invoices)->firstWhere('invoiceId', 'TX-DEBIT');

        $this->assertTrue($credit->isWalletTopUp);
        $this->assertSame(1000.0, $credit->amount, 'Invoice amounts convert out of minor units too');
        $this->assertSame('USD', $credit->currency);

        $this->assertFalse($debit->isWalletTopUp);
        $this->assertSame(9.5, $debit->amount);
    }

    /** A supplier being down must not take the sync with it. */
    public function test_a_read_failure_returns_empty_rather_than_throwing(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->assertSame([], $this->connector()->checkBalance());
    }

    /**
     * A brand with no record behind it must be asked about once, not once per offer.
     *
     * Zendit answers 404 for plenty of the brands its offers name. Caching only the
     * successes meant every offer of such a brand cost its own request, and against
     * a ten-a-minute ceiling the walk spent nearly its whole budget re-asking
     * questions it had already had answered. It managed nine products a slice.
     */
    public function test_a_brand_that_does_not_exist_is_only_looked_up_once(): void
    {
        Cache::flush();

        Http::fake([
            self::API.'/brands/*' => Http::response(['message' => 'NOT_FOUND'], 404),
            self::API.'/*'        => Http::response(['list' => [], 'total' => 0]),
        ]);

        $connector = new \App\Services\Suppliers\Connectors\ZenditConnector();

        $detail = new \ReflectionMethod($connector, 'brandDetail');
        $detail->setAccessible(true);

        $detail->invoke($connector, 'a-brand-with-no-record');
        $detail->invoke($connector, 'a-brand-with-no-record');
        $detail->invoke($connector, 'a-brand-with-no-record');

        $calls = 0;
        Http::assertSent(function ($request) use (&$calls) {
            if (str_contains($request->url(), '/brands/')) {
                $calls++;
            }

            return true;
        });

        // One request, not three: the answer is remembered, and a 404 is a settled
        // answer so it is not retried either.
        $this->assertSame(1, $calls, 'The 404 should be asked once and then remembered');
    }
}
