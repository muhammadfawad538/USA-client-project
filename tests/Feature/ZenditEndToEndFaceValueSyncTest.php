<?php

namespace Tests\Feature;

use App\Jobs\SyncSupplierCatalogJob;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\CurrencyConverter;
use App\Services\Suppliers\Connectors\ZenditConnector;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * End-to-end: a raw Zendit API response, through the real ZenditConnector, through
 * the actual catalogue sync job, into a freshly created Product row.
 *
 * ZenditConnectorTest already proves faceValueBlock() reads `send` over `price` in
 * isolation, and SupplierCatalogSyncTest already proves unified_key/face_value_*
 * are correctly derived from whatever faceValue a connector reports -- but using a
 * fake connector, never the real one. Neither test drives raw JSON containing both
 * `send` and `price` all the way through to a stored Product row, which is the gap
 * this closes: no stray HTTP call is made (Http::fake() + preventStrayRequests()),
 * and no production code is touched here.
 */
class ZenditEndToEndFaceValueSyncTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.zendit.io/v1';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        config([
            'services.zendit.api_key'           => 'sand_test-key',
            'services.zendit.base_url'          => self::API,
            // Scoped to vouchers only, so the sync doesn't also try the
            // topups/esim lines this test never stubs.
            'services.zendit.allowed_categories' => ['gift_cards'],
        ]);
    }

    public function test_a_new_zendit_product_is_created_from_send_not_price(): void
    {
        Http::fake([self::API.'/vouchers/offers*' => Http::response([
            'total' => 1, 'limit' => 200, 'offset' => 0, 'list' => [[
                'enabled'      => true,
                'offerId'      => 'ADIDAS_AT_001',
                'country'      => 'AT',
                'brand'        => 'adidas',
                'brandName'    => 'Adidas',
                'productType'  => 'VOUCHER',
                'deliveryType' => 'redemptionURL',
                'send'         => ['currency' => 'EUR', 'currencyDivisor' => 100, 'fixed' => 500],
                'price'        => ['currency' => 'USD', 'currencyDivisor' => 100, 'fixed' => 650],
                'cost'         => ['currency' => 'USD', 'currencyDivisor' => 100, 'fixed' => 590],
            ]],
        ], 200)]);

        $connector = new ZenditConnector();
        $this->app->instance(SupplierRegistry::class, new SupplierRegistry([$connector]));

        (new SyncSupplierCatalogJob('zendit'))->handle(
            app(SupplierRegistry::class),
            app(CurrencyConverter::class),
            app(\App\Services\AdminAlertService::class),
        );

        $this->assertSame(1, Product::count(), 'Exactly one product should be created, not a send/price duplicate pair');

        $product = Product::sole();

        $this->assertSame(5.0, (float) $product->face_value_amount);
        $this->assertSame('EUR', $product->face_value_currency);

        $this->assertStringContainsString('5 EUR', $product->name, 'The display name must be built from send, not price');
        $this->assertStringNotContainsString('6.5', $product->name);
        $this->assertStringNotContainsString('650', $product->name);

        // unified_key bakes the amount and currency in as its own segments
        // (Product::keyFor()) -- asserted on the actual segments rather than
        // the whole brand-normalised string, so this doesn't duplicate that
        // normalisation logic here.
        $keySegments = explode('|', $product->unified_key);
        $this->assertSame('5.00', $keySegments[3] ?? null, 'unified_key must be keyed on the 5.00 EUR face value');
        $this->assertSame('EUR', $keySegments[4] ?? null);

        $offer = SupplierProductOffer::where('product_id', $product->id)->sole();
        $this->assertSame(5.9, (float) $offer->cost_price, 'Supplier cost must remain 5.90 USD, untouched by the face-value fix');
        $this->assertSame('USD', $offer->currency);
    }
}
