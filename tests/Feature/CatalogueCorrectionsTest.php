<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Catalog\MediaRequirements;
use App\Services\Catalog\Regions;
use App\Services\Catalog\StoreCategory;
use App\Services\Suppliers\Data\SupplierProductData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The corrections the client raised on 26 Aug.
 *
 * Three separate things, all of them things a shopper would have hit:
 *
 *   an Xbox Live Gift Card was filed under Game Keys, because Keybin labels its whole
 *   catalogue "Game Key" and we believed it
 *
 *   region locks read as "TR only", which is not a warning anybody acts on
 *
 *   and the catalogue had no way to say which products were fit to show, which is what
 *   the sourcing work needs before it can start
 */
class CatalogueCorrectionsTest extends TestCase
{
    use RefreshDatabase;

    private function supplierProduct(string $name, string $brand = '', string $platform = '', string $type = 'Game Key'): SupplierProductData
    {
        return new SupplierProductData(
            supplierSku: 'sku-1',
            name: $name,
            costPrice: 10.0,
            currency: 'EUR',
            productType: $type,
            region: 'GLOBAL',
            platform: $platform,
            brand: $brand,
        );
    }

    // ------------------------------------------------- the category mismatch

    /**
     * The exact product the client screenshotted.
     *
     * Keybin calls everything it sells a "Game Key", so believing the supplier's label
     * put gift cards in with the keys. The two categories carry different storefront
     * rules, so this was not cosmetic.
     */
    public function test_an_xbox_gift_card_is_a_gaming_gift_card_not_a_game_key(): void
    {
        $this->assertSame(
            StoreCategory::GAMING_GIFT_CARDS,
            StoreCategory::classify($this->supplierProduct('Xbox Live Gift Card 25 USD', 'xbox', 'XBOX')),
        );
    }

    #[DataProvider('cardsMislabelledAsKeys')]
    public function test_a_card_is_never_filed_as_a_key(string $name, string $brand, string $expected): void
    {
        $this->assertSame($expected, StoreCategory::classify($this->supplierProduct($name, $brand)));
    }

    public static function cardsMislabelledAsKeys(): array
    {
        return [
            'xbox subscription card' => ['Xbox Live Gold Subscription Card 12 Months', 'xbox', StoreCategory::GAMING_GIFT_CARDS],
            'playstation store card' => ['PlayStation Store Gift Card 50 EUR', 'playstation', StoreCategory::GAMING_GIFT_CARDS],
            'steam wallet code'      => ['Steam Wallet Code 20 EUR', 'steam', StoreCategory::GAMING_GIFT_CARDS],
            'nintendo egift'         => ['Nintendo eShop e-Gift 25 EUR', 'nintendo', StoreCategory::GAMING_GIFT_CARDS],
            'amazon, not gaming'     => ['Amazon Gift Card 50 EUR', 'amazon', StoreCategory::GIFT_CARDS],
        ];
    }

    // ------------------------------------------------------------ brand names

    /**
     * A card states its own brand, so the dashboard should not show a dash.
     *
     * Suppliers send a brand for some products and nothing for others, which left
     * around ten thousand rows blank and the client asked about it.
     */
    #[DataProvider('cardsThatNameTheirBrand')]
    public function test_a_card_takes_the_brand_from_its_name(string $name, string $category, string $expected): void
    {
        $this->assertSame($expected, StoreCategory::brandFrom($name, $category));
    }

    public static function cardsThatNameTheirBrand(): array
    {
        return [
            'steam credit' => ['Steam Gift Card 10 EUR - Steam Key - Europe', StoreCategory::GAMING_GIFT_CARDS, 'steam'],
            'xbox'         => ['Xbox Live GOLD Subscription Card 3 Months', StoreCategory::GAMING_GIFT_CARDS, 'xbox'],
            'playstation'  => ['PlayStation Network Gift Card 100 USD - PSN', StoreCategory::GAMING_GIFT_CARDS, 'playstation'],
            'amazon'       => ['Amazon.co.uk 100 GBP', StoreCategory::GIFT_CARDS, 'amazon'],
            'longest wins' => ['Google Play Gift Card 25 CHF', StoreCategory::GIFT_CARDS, 'google play'],

            // Brands we do not keep a list of. Suppliers name a card brand first,
            // so what comes before the card wording is the brand.
            'unlisted brand'  => ['DoorDash Gift Card 50 USD - DoorDash Key', StoreCategory::GIFT_CARDS, 'doordash'],
            'two word brand'  => ['Media Markt Gift Card 50 EUR - GERMANY', StoreCategory::GIFT_CARDS, 'media markt'],
            'three word brand'=> ['Talk Home Mobile Gift Card 20 GBP', StoreCategory::GIFT_CARDS, 'talk home mobile'],
            'card not gift'   => ['BITSA CARD 25 EUR - Bitsa Key - EUROPE', StoreCategory::PAYMENT_CARDS, 'bitsa'],
        ];
    }

    /**
     * A game is never given the brand of the store it is delivered through.
     *
     * "Risk of Rain 2 Steam Key" is not a Steam product. A game's brand is its
     * publisher, and if the supplier does not say, blank is the honest answer.
     */
    #[DataProvider('gamesThatMustNotTakeAStoreName')]
    public function test_a_game_never_takes_its_store_as_a_brand(string $name, string $category): void
    {
        $this->assertNull(StoreCategory::brandFrom($name, $category));
    }

    public static function gamesThatMustNotTakeAStoreName(): array
    {
        return [
            'steam delivery'    => ['Risk of Rain 2 Steam Key GLOBAL', StoreCategory::GAME_KEYS],
            'rockstar delivery' => ['Red Dead Redemption 2 (PC) - Rockstar Key', StoreCategory::GAME_KEYS],
            'software'          => ['Microsoft Office 2021 Professional', StoreCategory::SOFTWARE],
        ];
    }

    // --------------------------------------------------- software versus games

    /**
     * A game sold for a console or a games store is a game, whatever its title says.
     *
     * The software brand list matches on "windows", so Final Fantasy XV Windows
     * Edition, Microsoft Flight Simulator and Age of Mythology were all filed under
     * Software. The client found it. Nobody sells antivirus for an Xbox, so the
     * platform is the stronger signal and is checked first.
     */
    #[DataProvider('gamesOnGamingPlatforms')]
    public function test_a_game_on_a_gaming_platform_is_not_software(string $name, string $platform): void
    {
        $this->assertSame(
            StoreCategory::GAME_KEYS,
            StoreCategory::classify($this->supplierProduct($name, '', $platform)),
        );
    }

    public static function gamesOnGamingPlatforms(): array
    {
        return [
            'windows in the title'   => ['FINAL FANTASY XV WINDOWS EDITION Steam Key GLOBAL', 'Steam'],
            'microsoft published'    => ['Microsoft Flight Simulator 2024 (Xbox Series X/S, Windows 10)', 'Xbox Live'],
            'windows in the bracket' => ['Age of Mythology: Retold (Xbox Series X/S, Windows 10)', 'XBOX'],
            'windows in the platform list' => ['Lies of P - Xbox One/Series/Windows EUROPE', 'Xbox Live'],

            // Microsoft Store sells both Windows and Xbox titles, so the platform
            // field cannot settle these. The console named in the title does.
            'console named in the title' => ['Middle-earth: Shadow of War - Windows 11/Xbox One Key - GLOBAL', 'Microsoft Store'],
            'console edition'            => ['Football Manager 26 Console Edition - Windows 11/Xbox Live Key', 'Microsoft Store'],
            'platform list in the title' => ['Palworld Xbox One / Xbox Series X|S / Windows AR - ARGENTINA', 'Other'],
        ];
    }

    /** And real software stays software. */
    #[DataProvider('actualSoftware')]
    public function test_real_software_is_still_software(string $name, string $platform): void
    {
        $this->assertSame(
            StoreCategory::SOFTWARE,
            StoreCategory::classify($this->supplierProduct($name, '', $platform)),
        );
    }

    public static function actualSoftware(): array
    {
        return [
            'office'    => ['Microsoft Office 2021 Professional Plus', 'PC'],
            'antivirus' => ['Norton 360 Deluxe 1 Year', 'PC'],
            'an os'     => ['Windows 11 Pro OEM Key', 'PC'],
            'adobe'     => ['Adobe Photoshop 2024', 'PC'],
            'on mobile' => ['BitDefender Total Security', 'MOBILE'],

            // Windows really is software, and it is sold on Microsoft Store too.
            'the os itself'  => ['Microsoft Windows 10 Pro Microsoft Key GLOBAL', 'Microsoft Store'],
            'an oem licence' => ['Microsoft Windows 7 OEM Professional PC Key', 'Microsoft Store'],
        ];
    }

    // ------------------------------------------------------- naming a region

    /** The client asked for country names, and the suppliers send five spellings. */
    #[DataProvider('regionSpellings')]
    public function test_a_region_reads_as_its_country_however_it_arrives(string $sent, string $expected): void
    {
        $this->assertSame($expected, \App\Services\Catalog\Regions::restrictionLabel($sent));
    }

    public static function regionSpellings(): array
    {
        return [
            'iso code'     => ['TR', 'Turkey only'],
            'lower word'   => ['turkey', 'Turkey only'],
            'upper word'   => ['SLOVENIA', 'Slovenia only'],
            'underscored'  => ['united_states', 'United States only'],
            'run together' => ['HONGKONG', 'Hong Kong only'],
            'alternative'  => ['CZECHREPUBLIC', 'Czechia only'],
            'a grouping'   => ['EMEA', 'Europe, Middle East and Africa only'],
            'worldwide'    => ['GLOBAL', 'Worldwide'],
        ];
    }

    /**
     * An unstated region must not read as worldwide.
     *
     * 1,194 products carry no region at all and 488 carry the supplier's "OTHER".
     * Badging either as Worldwide is a promise nothing backs.
     */
    #[DataProvider('regionsNobodyStated')]
    public function test_an_unstated_region_is_not_advertised_as_worldwide(?string $sent): void
    {
        $this->assertSame('Region not stated', \App\Services\Catalog\Regions::restrictionLabel($sent));
    }

    public static function regionsNobodyStated(): array
    {
        return [[null], [''], ['OTHER'], ['unknown']];
    }

    /** NA is Namibia. Reading it as North America sells a key nobody can redeem. */
    public function test_na_is_namibia(): void
    {
        $this->assertSame('Namibia only', \App\Services\Catalog\Regions::restrictionLabel('NA'));
    }

    /**
     * A platform the supplier calls "Other" is not a gaming platform.
     *
     * The first pass treated anything that was not PC or MOBILE as gaming, which put
     * a Dutch supermarket, a sports retailer and Netflix into Gaming Gift Cards.
     */
    #[DataProvider('cardsThatAreNotGaming')]
    public function test_a_non_gaming_card_is_not_filed_as_gaming(string $name, string $platform): void
    {
        $this->assertSame(
            StoreCategory::GIFT_CARDS,
            StoreCategory::classify($this->supplierProduct($name, '', $platform)),
        );
    }

    public static function cardsThatAreNotGaming(): array
    {
        return [
            'supermarket'   => ['Albert Heijn 50 EUR Gift Card - Belgium', 'Other'],
            'sportswear'    => ['Intersport Gift Card 20 EUR - SLOVENIA', 'Other'],
            'streaming'     => ['Netflix Gift Card 75 EUR - Europe', 'Other'],
            'fashion'       => ['Zalando Gift Card 50 EUR - AUSTRIA', 'Other'],
            'food delivery' => ['Grab Food Gift Card 3000000 VND - Vietnam', 'Other'],
            'apple'         => ['Apple iTunes Gift Card 9000 RUB - RUSSIA', 'Apple'],
            'google'        => ['Google Play Gift Card 25 CHF - Switzerland', 'Google play'],
        ];
    }

    /** The gaming ones still are, including where only the title says so. */
    #[DataProvider('cardsThatAreGaming')]
    public function test_a_gaming_card_is_still_gaming(string $name, string $platform): void
    {
        $this->assertSame(
            StoreCategory::GAMING_GIFT_CARDS,
            StoreCategory::classify($this->supplierProduct($name, '', $platform)),
        );
    }

    public static function cardsThatAreGaming(): array
    {
        return [
            'platform says so' => ['Some Wallet Card 20 EUR', 'PSN'],
            'title says so'    => ['Roblox Gift Card 800 Robux - Global', 'Other'],
            'eshop'            => ['Nintendo eShop Gift Card 20 USD - United States', 'Other'],
            'xbox'             => ['Xbox Live 12990 HUF Card', 'Xbox Live'],
        ];
    }

    /**
     * Stored value that is not tied to any one store is a payment card.
     *
     * Checked inside the card branch, because that branch returns before the payment
     * brands are otherwise looked at, and CasHlib is titled "Gift Card".
     */
    public function test_a_payment_brand_titled_gift_card_is_a_payment_card(): void
    {
        $this->assertSame(
            StoreCategory::PAYMENT_CARDS,
            StoreCategory::classify($this->supplierProduct('CasHlib Gift Card 300 PLN - Poland', '', 'Other')),
        );
    }

    /**
     * A denomination reads as a card even without the word "gift".
     *
     * "Xbox Live 12990 HUF Card" was the one the first pass still missed: games are
     * not sold as an amount followed by "Card", so an amount is what separates a
     * denomination from a title.
     */
    public function test_an_amount_followed_by_card_is_a_card(): void
    {
        $this->assertSame(
            StoreCategory::GAMING_GIFT_CARDS,
            StoreCategory::classify($this->supplierProduct('Xbox Live 12990 HUF Card', '', 'Xbox Live')),
        );
    }

    /**
     * The rule has to stay narrow.
     *
     * Plenty of games have "card" in the title, and filing Cardfight Vanguard as a
     * gift card would be the same mistake pointing the other way.
     */
    #[DataProvider('gamesWithCardInTheName')]
    public function test_a_game_with_card_in_its_name_is_still_a_game(string $name): void
    {
        $this->assertSame(
            StoreCategory::GAME_KEYS,
            StoreCategory::classify($this->supplierProduct($name, 'a publisher', 'STEAM')),
        );
    }

    public static function gamesWithCardInTheName(): array
    {
        return [
            ['Cardfight Vanguard Dear Days'],
            ['Card Shark'],
            ['Metal Gear Solid 2'],
            ['Cyberpunk 2077'],
        ];
    }

    // ------------------------------------------------------- country names

    /** "Turkey only" is a warning somebody acts on. "TR only" is not. */
    public function test_a_region_code_reads_as_a_country(): void
    {
        $this->assertSame('Turkey', Regions::name('TR'));
        $this->assertSame('United States', Regions::name('US'));
        $this->assertSame('Germany only', Regions::restrictionLabel('DE'));
        $this->assertSame('Worldwide', Regions::restrictionLabel('GLOBAL'));
    }

    /** Keybin writes regions as words, not codes, and both have to land in one place. */
    public function test_a_suppliers_word_form_normalises_to_the_same_country(): void
    {
        $this->assertSame('United States', Regions::name('united_states'));
        $this->assertSame('Turkey', Regions::name('turkey'));
        $this->assertSame('Worldwide', Regions::name('global'));
    }

    /**
     * An unrecognised code is left alone rather than guessed at.
     *
     * Showing "ZZ" is a small confusion. Naming it the wrong country is a customer
     * buying a key they cannot redeem.
     */
    public function test_an_unknown_code_is_not_invented_into_a_country(): void
    {
        $this->assertSame('ZZ', Regions::name('ZZ'));
    }

    public function test_the_selector_only_offers_regions_with_stock(): void
    {
        $available = Regions::availableFor(['DE', 'TR', 'GLOBAL', '']);

        $this->assertSame(['DE' => 'Germany', 'TR' => 'Turkey'], $available);
    }

    // ------------------------------------------------------------- media

    private function product(array $attributes = []): Product
    {
        $product = Product::create(array_merge([
            'slug'           => 'a-game',
            'name'           => 'A Game',
            'store_category' => StoreCategory::GAME_KEYS,
        ], $attributes));

        // The sku is unique per supplier, so it follows the slug rather than being
        // fixed — two fixtures in one test would otherwise collide.
        SupplierProductOffer::create([
            'product_id' => $product->id, 'supplier_key' => 'keybin', 'supplier_sku' => $product->slug,
            'cost_price' => 10.0, 'cost_price_usd' => 10.0, 'currency' => 'EUR', 'stock_available' => true,
        ]);

        return $product;
    }

    /** A game needs the lot: cover, more images, a trailer and a description. */
    public function test_a_game_with_everything_is_ready_to_show(): void
    {
        $product = $this->product([
            'image_url'   => 'https://cdn.test/cover.jpg',
            'gallery'     => ['https://cdn.test/cover.jpg', 'https://cdn.test/shot.jpg'],
            'video_url'   => 'https://video.test/trailer',
            'description' => 'A real description.',
        ]);

        $this->assertSame(MediaRequirements::READY, MediaRequirements::statusFor($product));
        $this->assertSame([], MediaRequirements::gapsFor($product));
    }

    /**
     * A gift card does not need a trailer, at the client's instruction.
     *
     * Requiring one would put every card permanently in the incomplete pile and make
     * the sourcing list useless, which is the opposite of the point.
     */
    public function test_a_gift_card_needs_only_a_cover_and_a_description(): void
    {
        $product = $this->product([
            'store_category' => StoreCategory::GIFT_CARDS,
            'image_url'      => 'https://cdn.test/card.png',
            'description'    => 'Spend it anywhere.',
        ]);

        $this->assertSame(MediaRequirements::READY, MediaRequirements::statusFor($product));
    }

    public function test_a_payment_card_needs_no_trailer_either(): void
    {
        $product = $this->product([
            'store_category' => StoreCategory::PAYMENT_CARDS,
            'image_url'      => 'https://cdn.test/card.png',
            'description'    => 'Stored value.',
        ]);

        $this->assertSame(MediaRequirements::READY, MediaRequirements::statusFor($product));
    }

    /** Partial is the useful middle: sellable today, better later. */
    public function test_a_game_missing_only_a_trailer_is_partial_not_missing(): void
    {
        $product = $this->product([
            'image_url'   => 'https://cdn.test/cover.jpg',
            'gallery'     => ['https://cdn.test/a.jpg', 'https://cdn.test/b.jpg'],
            'description' => 'A real description.',
        ]);

        $this->assertSame(MediaRequirements::PARTIAL, MediaRequirements::statusFor($product));
        $this->assertSame(['trailer'], MediaRequirements::gapsFor($product));
    }

    public function test_a_product_with_nothing_is_missing(): void
    {
        $product = $this->product();

        $this->assertSame(MediaRequirements::MISSING, MediaRequirements::statusFor($product));
        $this->assertContains('cover image', MediaRequirements::gapsFor($product));
        $this->assertContains('description', MediaRequirements::gapsFor($product));
    }

    /** The gaps are stored in words, so whoever sources them knows what to find. */
    public function test_the_gaps_are_recorded_against_the_product(): void
    {
        $product = $this->product(['image_url' => 'https://cdn.test/cover.jpg']);

        MediaRequirements::refresh($product);

        $this->assertSame(MediaRequirements::PARTIAL, $product->fresh()->media_status);
        $this->assertStringContainsString('description', $product->fresh()->media_gaps);
    }

    /** Sourced assets can be entered by hand and are marked as ours, not a supplier's. */
    public function test_assets_can_be_added_by_hand_and_are_marked_as_sourced(): void
    {
        $product = $this->product();
        $admin   = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->postJson(route('admin.products.media.update', $product), [
                'image_url'   => 'https://presskit.test/4k-cover.png',
                'gallery'     => "https://presskit.test/1.png\nhttps://presskit.test/2.png",
                'video_url'   => 'https://youtube.test/trailer',
                'description' => 'Sourced from the publisher press kit.',
            ])
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $product->refresh();

        $this->assertSame(MediaRequirements::READY, $product->media_status);
        $this->assertSame(MediaRequirements::SOURCE_MANUAL, $product->media_source);
        $this->assertCount(2, $product->gallery);
    }

    /** Raising a product for sourcing is recorded, so it is not raised twice. */
    public function test_a_product_can_be_flagged_for_sourcing(): void
    {
        $product = $this->product();
        $admin   = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]);

        $this->actingAs($admin)->postJson(route('admin.products.media.flag', $product))->assertOk();

        $this->assertNotNull($product->fresh()->media_flagged_at);
    }

    public function test_products_can_be_filtered_by_what_they_are_missing(): void
    {
        $this->product(['slug' => 'bare', 'name' => 'Bare Product']);
        $this->product([
            'slug' => 'complete', 'name' => 'Complete Product',
            'store_category' => StoreCategory::GIFT_CARDS,
            'image_url' => 'https://cdn.test/c.png', 'description' => 'Done.',
        ]);

        $this->artisan('catalog:audit-media');

        $data = $this->actingAs(\App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]))
            ->get(route('admin.products.data').'?draw=1&start=0&length=10&media=missing')
            ->assertOk()
            ->json();

        $this->assertSame(1, $data['recordsFiltered']);
        $this->assertStringContainsString('Bare Product', $data['data'][0]['name']);
    }

    // ------------------------------------------------ new releases & picker

    public function test_the_new_releases_page_loads(): void
    {
        $this->product([
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'region_code'           => 'GLOBAL',
            'release_date'          => now()->subWeek()->toDateString(),
        ]);

        $this->get(route('shop.new-releases'))->assertOk()->assertSee('A Game');
    }

    /** The picker searches everything and stacks its filters. */
    public function test_the_picker_narrows_by_more_than_one_thing_at_once(): void
    {
        $this->product([
            'slug' => 'steam-game', 'name' => 'Steam Game',
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'region_code' => 'GLOBAL', 'platform' => 'STEAM',
        ]);
        $this->product([
            'slug' => 'xbox-game', 'name' => 'Xbox Game',
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'region_code' => 'GLOBAL', 'platform' => 'XBOX',
        ]);

        $this->get(route('shop.picker', ['platform' => 'STEAM']))
            ->assertOk()
            ->assertSee('Steam Game')
            ->assertDontSee('Xbox Game');

        $this->get(route('shop.picker', ['platform' => 'STEAM', 'q' => 'Xbox']))
            ->assertOk()
            ->assertDontSee('Steam Game');
    }
}
