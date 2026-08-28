<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Catalog\StoreCategory;
use App\Services\Suppliers\Connectors\KeybinConnector;
use App\Services\Suppliers\Connectors\ReloadlyConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Imagery and copy for the storefront.
 *
 * The catalogue held nothing but names and prices, so every shop page was text on a
 * card, while the suppliers were sending artwork we discarded at import.
 *
 * The field names here come from each supplier's own specification rather than from
 * guessing at their responses: Keybin's Open API 1.5.5 (ProductWithListingDto),
 * Reloadly's product payload, and Zendit's /brands/{brand} endpoint. That matters
 * because the obvious guesses are wrong — Zendit's offers carry no imagery at all,
 * which is exactly why nothing was being captured.
 */
class ProductMediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * A merchant listing that passes the client's quality rules.
     *
     * Shaped from the connector's own checks rather than invented: active, real
     * stock, and a merchant rating nested under `merchant.rating` with the order
     * count and bad-key percentage the rules read.
     */
    private static function listing(): array
    {
        return [
            'id'          => 'l-1',
            'isActive'    => true,
            'activeStock' => 5,
            'canDeliver'  => true,
            'price'       => ['price' => 20.0, 'currency' => 'EUR'],
            'merchant'    => ['rating' => [
                'rating'            => 5.0,
                'numberOfOrders'    => 500,
                'badKeysPercentage' => 0,
            ]],
        ];
    }

    // ------------------------------------------------------------- keybin

    /** Keybin sends the most: cover, further images, a trailer and requirements. */
    public function test_keybin_media_is_captured(): void
    {
        config(['services.keybin.api_key' => 'test-key', 'services.keybin.base_url' => 'https://api.keybin.test']);

        Http::fake(['https://api.keybin.test/*' => Http::response(['data' => [[
            'id'           => '123',
            'name'         => 'Cyberpunk 2077',
            'description'  => 'An open world adventure.',
            'image'        => 'https://cdn.keybin.test/cover.jpg',
            'image2'       => 'https://cdn.keybin.test/shot-1.jpg',
            'image3'       => 'https://cdn.keybin.test/cover.jpg',   // repeated on purpose
            'video'        => 'https://youtube.test/trailer',
            'requirements' => [
                'minimal' => [
                    'reqsystem' => 'Windows 10',
                    'reqmemory' => '8 GB RAM',
                ],
            ],
            'restrictionsNotice' => 'Not for resale in RU',
            'restrictions'       => ['pegi_violence' => true],
            'publisher'    => 'CD Projekt',
            'region'       => ['code' => 'global'],
            'platform'     => ['name' => 'STEAM'],
            'listings'     => [self::listing()],
        ]], 'total' => 1])]);

        $products = iterator_to_array((new KeybinConnector())->getCatalog());

        $this->assertNotEmpty($products, 'The fixture must produce a qualifying listing');

        $product = $products[0];

        $this->assertSame('https://cdn.keybin.test/cover.jpg', $product->imageUrl);
        $this->assertSame('https://youtube.test/trailer', $product->videoUrl);
        $this->assertSame('An open world adventure.', $product->description);
        $this->assertSame('CD Projekt', $product->publisher);
        $this->assertStringContainsString('Windows 10', $product->requirements);
        $this->assertStringContainsString('8 GB RAM', $product->requirements);
        $this->assertStringContainsString('RU', $product->restrictions);
    }

    /** Keybin numbers its images rather than sending an array, and repeats them. */
    public function test_a_repeated_image_is_not_listed_twice(): void
    {
        config(['services.keybin.api_key' => 'test-key', 'services.keybin.base_url' => 'https://api.keybin.test']);

        Http::fake(['https://api.keybin.test/*' => Http::response(['data' => [[
            'id' => '1', 'name' => 'A Game',
            'image' => 'https://cdn.keybin.test/a.jpg',
            'image2' => 'https://cdn.keybin.test/a.jpg',
            'image3' => '',
            'listings' => [self::listing()],
        ]], 'total' => 1])]);

        $this->assertSame(
            ['https://cdn.keybin.test/a.jpg'],
            iterator_to_array((new KeybinConnector())->getCatalog())[0]->gallery
        );
    }

    // ----------------------------------------------------------- reloadly

    public function test_reloadly_card_artwork_is_captured(): void
    {
        config([
            'services.reloadly.client_id'     => 'id',
            'services.reloadly.client_secret' => 'secret',
            'services.reloadly.base_url'      => 'https://giftcards.reloadly.test',
        ]);

        Http::fake([
            'https://auth.reloadly.com/*'         => Http::response(['access_token' => 'tok']),
            'https://giftcards.reloadly.test/*'   => Http::response(['content' => [[
                'productId'   => 9,
                'productName' => 'Netflix',
                'logoUrls'    => ['https://cdn.reloadly.test/netflix.png'],
                'brand'       => ['brandName' => 'Netflix', 'logoUrl' => 'https://cdn.reloadly.test/brand.png'],
                'country'     => ['isoName' => 'US', 'flagUrl' => 'https://flags.test/us.svg'],
                'senderCurrencyCode' => 'USD',
                'recipientCurrencyCode' => 'USD',
                'fixedSenderDenominations' => [10.0],
                'fixedRecipientDenominations' => [10.0],
                'minSenderDenomination' => 10.0,
                'minRecipientDenomination' => 10.0,
            ]], 'last' => true]),
        ]);

        $product = iterator_to_array((new ReloadlyConnector())->getCatalog())[0];

        $this->assertSame('https://cdn.reloadly.test/netflix.png', $product->imageUrl);
        $this->assertContains('https://cdn.reloadly.test/brand.png', $product->gallery);
    }

    /**
     * The country flag sits in the same payload and is not the product.
     *
     * Putting it on a card would show a shopper a flag where the gift card should be.
     */
    public function test_the_country_flag_is_not_treated_as_product_artwork(): void
    {
        config([
            'services.reloadly.client_id'     => 'id',
            'services.reloadly.client_secret' => 'secret',
            'services.reloadly.base_url'      => 'https://giftcards.reloadly.test',
        ]);

        Http::fake([
            'https://auth.reloadly.com/*'       => Http::response(['access_token' => 'tok']),
            'https://giftcards.reloadly.test/*' => Http::response(['content' => [[
                'productId' => 9, 'productName' => 'Netflix',
                'logoUrls'  => ['https://cdn.reloadly.test/netflix.png'],
                'country'   => ['isoName' => 'US', 'flagUrl' => 'https://flags.test/us.svg'],
                'senderCurrencyCode' => 'USD', 'recipientCurrencyCode' => 'USD',
                'fixedSenderDenominations' => [10.0], 'fixedRecipientDenominations' => [10.0],
                'minSenderDenomination' => 10.0, 'minRecipientDenomination' => 10.0,
            ]], 'last' => true]),
        ]);

        $product = iterator_to_array((new ReloadlyConnector())->getCatalog())[0];

        $this->assertNotContains('https://flags.test/us.svg', $product->gallery);
    }

    // ------------------------------------------------------------ backfill

    /**
     * A catalogue imported before these columns existed must gain its artwork.
     *
     * `firstOrCreate` only writes on creation, so the first sync after adding media
     * left all thirty-five thousand staging products with no image at all. Re-syncing
     * has to fill them in, or the shop stays text-only forever.
     */
    public function test_an_existing_product_gains_media_on_the_next_sync(): void
    {
        config(['services.keybin.api_key' => 'test-key', 'services.keybin.base_url' => 'https://api.keybin.test']);

        $existing = Product::create([
            'unified_key' => Product::identityFor(
                \App\Services\Catalog\StoreCategory::GAME_KEYS,
                'cd projekt',
                'Cyberpunk 2077',
                'GLOBAL',
                'STEAM'
            ),
            'name'        => 'Cyberpunk 2077',
            'slug'        => 'cyberpunk-2077',
        ]);

        $this->assertNull($existing->image_url);

        Http::fake(['https://api.keybin.test/*' => Http::response(['data' => [[
            'id' => '123', 'name' => 'Cyberpunk 2077',
            'image' => 'https://cdn.keybin.test/cover.jpg',
            'description' => 'An open world adventure.',
            'publisher' => 'CD Projekt',
            'region' => ['code' => 'global'],
            'platform' => ['name' => 'STEAM'],
            'listings' => [self::listing()],
        ]], 'total' => 1])]);

        (new \App\Jobs\SyncSupplierCatalogJob('keybin'))->handle(
            app(\App\Services\Suppliers\SupplierRegistry::class),
            app(\App\Services\CurrencyConverter::class),
            app(\App\Services\AdminAlertService::class),
        );

        $this->assertSame('https://cdn.keybin.test/cover.jpg', $existing->fresh()->image_url);
        $this->assertSame('An open world adventure.', $existing->fresh()->description);
    }

    /** A description someone edited by hand is not overwritten by the supplier. */
    public function test_a_manually_edited_product_keeps_its_own_copy(): void
    {
        config(['services.keybin.api_key' => 'test-key', 'services.keybin.base_url' => 'https://api.keybin.test']);

        $existing = Product::create([
            'unified_key' => Product::identityFor(
                \App\Services\Catalog\StoreCategory::GAME_KEYS,
                'cd projekt',
                'Cyberpunk 2077',
                'GLOBAL',
                'STEAM'
            ),
            'name'        => 'Cyberpunk 2077',
            'slug'        => 'cyberpunk-2077',
            'description' => 'Our own copy.',
            'is_edited'   => true,
        ]);

        Http::fake(['https://api.keybin.test/*' => Http::response(['data' => [[
            'id' => '123', 'name' => 'Cyberpunk 2077',
            'description' => 'Supplier copy.',
            'region' => ['code' => 'global'],
            'platform' => ['name' => 'STEAM'],
            'listings' => [self::listing()],
        ]], 'total' => 1])]);

        (new \App\Jobs\SyncSupplierCatalogJob('keybin'))->handle(
            app(\App\Services\Suppliers\SupplierRegistry::class),
            app(\App\Services\CurrencyConverter::class),
            app(\App\Services\AdminAlertService::class),
        );

        $this->assertSame('Our own copy.', $existing->fresh()->description);
    }

    // --------------------------------------------------------- storefront

    private function shopProduct(array $attributes = []): Product
    {
        $product = Product::create(array_merge([
            'slug'                  => 'cyberpunk',
            'name'                  => 'Cyberpunk 2077',
            'store_category'        => StoreCategory::GAME_KEYS,
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'region_code'           => 'GLOBAL',
        ], $attributes));

        SupplierProductOffer::create([
            'product_id' => $product->id, 'supplier_key' => 'keybin', 'supplier_sku' => 'k-1',
            'cost_price' => 20.0, 'cost_price_usd' => 20.0, 'currency' => 'EUR', 'stock_available' => true,
        ]);

        return $product;
    }

    public function test_a_product_page_shows_its_media(): void
    {
        $this->shopProduct([
            'image_url'    => 'https://cdn.keybin.test/cover.jpg',
            'gallery'      => ['https://cdn.keybin.test/cover.jpg', 'https://cdn.keybin.test/shot.jpg'],
            'video_url'    => 'https://youtube.test/trailer',
            'description'  => 'An open world adventure.',
            'requirements' => "Windows 10\n8 GB RAM",
        ]);

        $this->get(route('shop.product', 'cyberpunk'))
            ->assertOk()
            ->assertSee('cover.jpg', false)
            ->assertSee('shot.jpg', false)
            ->assertSee('Watch the trailer')
            ->assertSee('An open world adventure.')
            ->assertSee('System requirements')
            ->assertSee('8 GB RAM');
    }

    /**
     * A product from a supplier that sends no artwork still sells.
     *
     * Relograde sends none at all, so a page that assumed an image would break for a
     * whole supplier's catalogue. It falls back to a lettered tile rather than a
     * broken image.
     */
    public function test_a_product_without_media_still_renders(): void
    {
        $this->shopProduct(['image_url' => null, 'gallery' => null, 'description' => null]);

        $this->get(route('shop.product', 'cyberpunk'))
            ->assertOk()
            ->assertSee('Cyberpunk 2077')
            ->assertDontSee('System requirements')
            ->assertDontSee('About this product');
    }

    public function test_a_card_falls_back_to_a_letter_when_there_is_no_image(): void
    {
        $this->shopProduct(['image_url' => null]);

        $this->get(route('shop.category', StoreCategory::GAME_KEYS))
            ->assertOk()
            ->assertSee('dv-card-fallback', false);
    }

    public function test_a_card_shows_the_cover_when_there_is_one(): void
    {
        $this->shopProduct(['image_url' => 'https://cdn.keybin.test/cover.jpg']);

        $this->get(route('shop.category', StoreCategory::GAME_KEYS))
            ->assertOk()
            ->assertSee('cdn.keybin.test/cover.jpg', false);
    }
}
