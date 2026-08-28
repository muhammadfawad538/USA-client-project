<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\Catalog\StoreCategory;
use App\Services\Suppliers\Data\SupplierProductData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The storefront categories and the visibility rules attached to them.
 *
 * From the brand assets portfolio (21 Aug), scoped by the client's correction on
 * 24 Aug: these rules govern the **storefront only**. G2G, G2A and Eneba carry
 * whatever we choose to sell there, unrestricted. What the rules protect is a buyer
 * on the client's own site being shown a key that will not redeem where they live.
 *
 * The distinction the client drew, in their words: if it adds balance it is a gaming
 * gift card, if it unlocks one named title it is a game key.
 */
class StoreCategoryTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $attributes = []): SupplierProductData
    {
        return new SupplierProductData(
            supplierSku: 'sku-1',
            name: $attributes['name'] ?? 'Something',
            costPrice: 10.0,
            currency: 'EUR',
            productType: $attributes['type'] ?? null,
            region: $attributes['region'] ?? 'GLOBAL',
            platform: $attributes['platform'] ?? null,
            brand: $attributes['brand'] ?? null,
        );
    }

    // ---------------------------------------------------------- classifying

    #[DataProvider('classifications')]
    public function test_products_land_in_the_right_category(array $attributes, string $expected): void
    {
        $this->assertSame($expected, StoreCategory::classify($this->product($attributes)));
    }

    public static function classifications(): array
    {
        return [
            // A key unlocks one named title.
            'a steam game key' => [['type' => 'Game Key', 'name' => 'Cyberpunk 2077', 'platform' => 'STEAM'], StoreCategory::GAME_KEYS],
            'a cd key'         => [['type' => 'cdkey', 'name' => 'Hogwarts Legacy'], StoreCategory::GAME_KEYS],

            // A card adds balance to a gaming account.
            'a psn wallet card'   => [['type' => 'gamecard', 'brand' => 'playstation', 'name' => 'PSN 50 EUR'], StoreCategory::GAMING_GIFT_CARDS],
            'nintendo eshop'      => [['type' => 'giftcard', 'brand' => 'nintendo eshop', 'name' => 'Nintendo eShop 25 EUR'], StoreCategory::GAMING_GIFT_CARDS],
            'roblox robux'        => [['type' => 'giftcard', 'brand' => 'roblox', 'name' => 'Roblox Robux 10 USD'], StoreCategory::GAMING_GIFT_CARDS],
            'game time'           => [['type' => 'gamecard', 'brand' => 'world of warcraft', 'name' => 'World of Warcraft 60 days'], StoreCategory::GAMING_GIFT_CARDS],

            // If a non-gamer would still want it, it is a plain gift card.
            'amazon'  => [['type' => 'giftcard', 'brand' => 'amazon', 'name' => 'Amazon 50 EUR'], StoreCategory::GIFT_CARDS],
            'netflix' => [['type' => 'giftcard', 'brand' => 'netflix', 'name' => 'Netflix 25 EUR'], StoreCategory::GIFT_CARDS],
            'spotify' => [['type' => 'giftcard', 'brand' => 'spotify', 'name' => 'Spotify 10 EUR'], StoreCategory::GIFT_CARDS],

            // Stored value that is not tied to one store.
            'paysafecard' => [['type' => 'payment-card', 'brand' => 'paysafecard', 'name' => 'paysafecard 25 EUR'], StoreCategory::PAYMENT_CARDS],
            'a paypal card by brand alone' => [['type' => 'voucher', 'brand' => 'paypal', 'name' => 'PayPal 50 USD'], StoreCategory::PAYMENT_CARDS],

            'an esim'    => [['type' => 'eSIM', 'name' => 'Europe 5GB 30 days'], StoreCategory::ESIMS],
            'a top up'   => [['type' => 'Mobile Top-Up', 'name' => 'Vodafone 10 EUR'], StoreCategory::TELECOMMUNICATIONS],
            'a recharge' => [['type' => 'recharge', 'name' => 'Airtel 5 USD'], StoreCategory::TELECOMMUNICATIONS],

            // Software before gaming: an Office key is a licence, not a game.
            'office'    => [['type' => 'Software', 'name' => 'Microsoft Office 2021'], StoreCategory::SOFTWARE],
            'antivirus' => [['type' => 'cdkey', 'brand' => 'norton', 'name' => 'Norton 360 1 year'], StoreCategory::SOFTWARE],
            'a vpn'     => [['type' => 'giftcard', 'brand' => 'nordvpn', 'name' => 'NordVPN 12 months'], StoreCategory::SOFTWARE],

            'something unrecognisable' => [['type' => null, 'name' => 'Mystery item'], StoreCategory::OTHER],
        ];
    }

    // ------------------------------------------------- storefront visibility

    /** A region-locked game key is kept off the storefront, and only the storefront. */
    public function test_a_region_locked_game_key_is_hidden_from_the_storefront(): void
    {
        [$visibility, $note] = StoreCategory::storefrontVisibility(StoreCategory::GAME_KEYS, 'DE');

        $this->assertSame(StoreCategory::HIDDEN, $visibility);
        $this->assertStringContainsString('worldwide only', $note);
        $this->assertStringContainsString('DE', $note);
    }

    /**
     * The correction that matters.
     *
     * This same product is perfectly sellable on G2G, G2A and Eneba. Nothing in the
     * category rules touches a marketplace listing, and an earlier build had it
     * blocking them, which the client caught.
     */
    public function test_nothing_here_restricts_a_marketplace(): void
    {
        $this->assertTrue(StoreCategory::marketplacesAllow());
    }

    public function test_a_worldwide_game_key_is_shown_to_everyone(): void
    {
        $this->assertSame(
            StoreCategory::VISIBLE_GLOBALLY,
            StoreCategory::storefrontVisibility(StoreCategory::GAME_KEYS, 'GLOBAL')[0],
        );
    }

    /**
     * An unknown region is not a global one.
     *
     * The supplier not saying where a key works is not evidence that it works
     * everywhere. The client raised exactly this about the Keybin catalogue: a
     * region-restricted key must never be advertised as global. Same principle as
     * never inventing a currency.
     */
    public function test_an_unstated_region_is_not_treated_as_worldwide(): void
    {
        [$visibility, $note] = StoreCategory::storefrontVisibility(StoreCategory::GAME_KEYS, null);

        $this->assertSame(StoreCategory::HIDDEN, $visibility);
        $this->assertStringContainsString('unstated', $note);
    }

    /** Elsewhere, a region-locked product is shown to buyers in its own region. */
    #[DataProvider('regionToggleCategories')]
    public function test_region_locked_stock_is_shown_in_its_own_region(string $category): void
    {
        [$visibility, $note] = StoreCategory::storefrontVisibility($category, 'DE', 'amazon');

        $this->assertSame(StoreCategory::VISIBLE_IN_REGION, $visibility);
        $this->assertStringContainsString('DE', $note);
    }

    public static function regionToggleCategories(): array
    {
        return [
            [StoreCategory::GIFT_CARDS],
            [StoreCategory::PAYMENT_CARDS],
            [StoreCategory::SOFTWARE],
        ];
    }

    /**
     * "Other" is a queue to review, not a shelf to browse.
     *
     * It was on the storefront, which put "Other, 0 products" in the navigation and,
     * worse, meant a product nothing could classify was still offered for sale.
     */
    public function test_the_catch_all_category_is_not_sold_on_the_storefront(): void
    {
        $this->assertFalse(StoreCategory::onStorefront(StoreCategory::OTHER));
        $this->assertArrayNotHasKey(StoreCategory::OTHER, StoreCategory::storefrontCategories());
    }

    /**
     * Gaming gift cards changed on 25 Aug.
     *
     * They were dropped for being region-locked, like game keys. The client would
     * rather sell them inside their own region than not at all, which is the opposite
     * call to the one made for keys and worth pinning so it is not "tidied" back.
     */
    public function test_a_region_locked_gaming_gift_card_is_now_shown_in_its_region(): void
    {
        $this->assertSame(
            StoreCategory::VISIBLE_IN_REGION,
            StoreCategory::storefrontVisibility(StoreCategory::GAMING_GIFT_CARDS, 'DE')[0],
        );
    }

    /** And a global one in those categories is shown to everyone. */
    public function test_a_global_gift_card_is_shown_to_everyone(): void
    {
        $this->assertSame(
            StoreCategory::VISIBLE_GLOBALLY,
            StoreCategory::storefrontVisibility(StoreCategory::GIFT_CARDS, 'GLOBAL', 'amazon')[0],
        );
    }

    // ------------------------------------------------- storefront selection

    /**
     * eSIMs and telecoms come off the storefront entirely, per the client on 25 Aug.
     * They still sell on the marketplaces, which are unrestricted.
     */
    #[DataProvider('offStorefrontCategories')]
    public function test_a_category_the_client_removed_is_not_on_the_storefront(string $category): void
    {
        [$visibility, $note] = StoreCategory::storefrontVisibility($category, 'GLOBAL');

        $this->assertSame(StoreCategory::HIDDEN, $visibility);
        $this->assertStringContainsString('marketplaces only', strtolower($note));
        $this->assertFalse(StoreCategory::onStorefront($category));
    }

    public static function offStorefrontCategories(): array
    {
        return [[StoreCategory::ESIMS], [StoreCategory::TELECOMMUNICATIONS]];
    }

    public function test_the_shop_navigation_only_carries_categories_it_sells(): void
    {
        $shown = array_keys(StoreCategory::storefrontCategories());

        $this->assertContains(StoreCategory::GIFT_CARDS, $shown);
        $this->assertNotContains(StoreCategory::ESIMS, $shown);
        $this->assertNotContains(StoreCategory::TELECOMMUNICATIONS, $shown);
    }

    /**
     * Gift cards are the one category gated on the brand.
     *
     * The catalogue holds thousands of regional names nobody recognises, and a shop
     * full of those is clutter rather than choice. Every brand still sells on the
     * marketplaces.
     */
    public function test_a_gift_card_from_an_unknown_brand_is_not_sold_on_the_storefront(): void
    {
        [$visibility, $note] = StoreCategory::storefrontVisibility(StoreCategory::GIFT_CARDS, 'GLOBAL', 'some regional brand');

        $this->assertSame(StoreCategory::HIDDEN, $visibility);
        $this->assertStringContainsString('brands the storefront carries', $note);
    }

    public function test_a_brand_is_matched_loosely_enough_to_cover_its_variants(): void
    {
        $this->assertTrue(StoreCategory::isPopularBrand('Amazon.de'));
        $this->assertTrue(StoreCategory::isPopularBrand('amazon us'));
        $this->assertFalse(StoreCategory::isPopularBrand('a shop nobody has heard of'));
        $this->assertFalse(StoreCategory::isPopularBrand(null));
    }

    /** The brand rule applies to gift cards alone, not to every category. */
    public function test_other_categories_are_not_gated_on_the_brand(): void
    {
        $this->assertSame(
            StoreCategory::VISIBLE_GLOBALLY,
            StoreCategory::storefrontVisibility(StoreCategory::PAYMENT_CARDS, 'GLOBAL', 'an obscure brand')[0],
        );
    }

    /** Nothing to filter on and nothing proving it is global, so it waits for a person. */
    public function test_a_gift_card_with_no_region_waits_rather_than_defaulting(): void
    {
        $this->assertSame(
            StoreCategory::HIDDEN,
            StoreCategory::storefrontVisibility(StoreCategory::GIFT_CARDS, null)[0],
        );
    }

    public function test_every_category_is_defined(): void
    {
        $this->assertCount(8, StoreCategory::all());

        foreach (StoreCategory::all() as $key => $definition) {
            $this->assertNotEmpty($definition['label'], $key.' needs a label');
            $this->assertNotEmpty($definition['rule'], $key.' needs its rule written down');
        }
    }

    // ------------------------------------------------------------ backfill

    /** The command that classifies everything imported before the rules existed. */
    public function test_the_backfill_classifies_existing_products(): void
    {
        $amazon = Product::create([
            'slug' => 'amazon-50', 'name' => 'Amazon 50 EUR', 'category' => 'giftcard',
            'product_type' => 'giftcard', 'brand_name' => 'amazon', 'region_code' => 'DE',
        ]);   // amazon is on the storefront's brand list

        $key = Product::create([
            'slug' => 'cyberpunk', 'name' => 'Cyberpunk 2077', 'category' => 'Game Key',
            'product_type' => 'Game Key', 'platform' => 'STEAM', 'region_code' => 'DE',
        ]);

        $this->artisan('catalog:classify')->assertExitCode(0);

        $this->assertSame(StoreCategory::GIFT_CARDS, $amazon->fresh()->store_category);
        $this->assertSame(
            StoreCategory::VISIBLE_IN_REGION,
            $amazon->fresh()->storefront_visibility,
            'A region-locked gift card is shown to buyers in that region'
        );

        $this->assertSame(StoreCategory::GAME_KEYS, $key->fresh()->store_category);
        $this->assertSame(
            StoreCategory::HIDDEN,
            $key->fresh()->storefront_visibility,
            'A region-locked game key is kept off the storefront'
        );
    }

    /** The supplier's own wording is left alone, because their support desk uses it. */
    public function test_the_backfill_does_not_overwrite_the_suppliers_category(): void
    {
        $product = Product::create([
            'slug' => 'amazon-50', 'name' => 'Amazon 50 EUR', 'category' => 'giftcard',
            'product_type' => 'giftcard', 'brand_name' => 'amazon', 'region_code' => 'GLOBAL',
        ]);

        $this->artisan('catalog:classify');

        $this->assertSame('giftcard', $product->fresh()->category);
    }

    // -------------------------------------------------------------- screen

    /** The client has to be able to see a category's stock on its own. */
    public function test_products_can_be_filtered_by_store_category(): void
    {
        Product::create(['slug' => 'amazon-50', 'name' => 'Amazon 50 EUR', 'store_category' => StoreCategory::GIFT_CARDS]);
        Product::create(['slug' => 'psn-50', 'name' => 'PSN 50 EUR', 'store_category' => StoreCategory::GAMING_GIFT_CARDS]);

        $data = $this->actingAs(\App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]))
            ->get(route('admin.products.data').'?draw=1&start=0&length=10&store_category='.StoreCategory::GAMING_GIFT_CARDS)
            ->assertOk()
            ->json();

        $this->assertSame(1, $data['recordsFiltered']);
        $this->assertStringContainsString('PSN', $data['data'][0]['name']);
    }

    /** And to see what the storefront rules are holding back. */
    public function test_products_held_off_the_storefront_can_be_listed_on_their_own(): void
    {
        Product::create(['slug' => 'cyberpunk-de', 'name' => 'Cyberpunk 2077 DE', 'store_category' => StoreCategory::GAME_KEYS, 'storefront_visibility' => StoreCategory::HIDDEN, 'storefront_note' => 'Locked to DE.']);
        Product::create(['slug' => 'cyberpunk-ww', 'name' => 'Cyberpunk 2077 Global', 'store_category' => StoreCategory::GAME_KEYS, 'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY]);

        $data = $this->actingAs(\App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]))
            ->get(route('admin.products.data').'?draw=1&start=0&length=10&storefront='.StoreCategory::HIDDEN)
            ->assertOk()
            ->json();

        $this->assertSame(1, $data['recordsFiltered']);
        $this->assertStringContainsString('Not on storefront', $data['data'][0]['category']);
    }

    /** Re-running it is not supposed to churn every row's timestamp. */
    public function test_reclassifying_does_not_touch_updated_at(): void
    {
        $product = Product::create([
            'slug' => 'amazon-50', 'name' => 'Amazon 50 EUR', 'product_type' => 'giftcard',
            'brand_name' => 'amazon', 'region_code' => 'GLOBAL',
        ]);

        $before = $product->fresh()->updated_at;

        $this->artisan('catalog:classify', ['--fresh' => true]);

        $this->assertEquals($before, $product->fresh()->updated_at);
    }
}
