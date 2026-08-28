<?php

namespace Tests\Feature;

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Work held back until the client has been walked through it.
 *
 * Accounts, basket, support, pre-orders, gift cards, DV Gold and the blog are all
 * finished and tested. They are hidden on staging so the client meets them in an
 * update they can follow rather than finding half of them by accident.
 *
 * A 404 rather than a hidden link. A link taken out of a menu conceals nothing if the
 * URL still answers, and the client's review account is exactly the sort of place
 * somebody types a guessed address.
 *
 * On by default, so every other test exercises the real thing. Only staging turns it
 * off, and turning it back on reveals the lot with no data touched.
 */
class UnannouncedModulesTest extends TestCase
{
    use RefreshDatabase;

    private function hide(): void
    {
        config(['storefront.preview_modules' => false]);
    }

    // ------------------------------------------------------------- hidden

    /** @return array<int, array<int, string>> */
    public static function heldBackRoutes(): array
    {
        return [
            ['shop.basket'],
            ['shop.login'],
            ['shop.register'],
            ['shop.gift-cards'],
            ['shop.preorders'],
            ['shop.blog'],
        ];
    }

    #[DataProvider('heldBackRoutes')]
    public function test_a_held_back_page_is_not_found(string $route): void
    {
        $this->hide();

        $this->get(route($route))->assertNotFound();
    }

    public function test_the_admin_support_queue_is_hidden_too(): void
    {
        $this->hide();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('admin.support.index'))
            ->assertNotFound();
    }

    public function test_the_content_screens_are_hidden_too(): void
    {
        $this->hide();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('admin.content.posts.index'))
            ->assertNotFound();
    }

    /**
     * The navigation loses the links too, so nothing points at a 404.
     *
     * Asserted on the account nav rather than on the words: "Gift Cards" is also a
     * catalogue category and is legitimately still on the page.
     */
    public function test_the_shop_navigation_does_not_advertise_them(): void
    {
        $this->hide();

        $this->get(route('shop.home'))
            ->assertOk()
            ->assertDontSee('dv-account-nav', false)
            ->assertDontSee('Pre-orders')
            ->assertDontSee('Sign in');
    }

    // ------------------------------------------------------------ visible

    /**
     * The half that has been announced keeps working.
     *
     * Hiding the rest must not take the shop with it: the catalogue is what the
     * client is being shown.
     */
    public function test_the_shop_itself_is_unaffected(): void
    {
        $this->hide();

        $this->get(route('shop.home'))->assertOk();
        $this->get(route('shop.category', \App\Services\Catalog\StoreCategory::GIFT_CARDS))->assertOk();
        $this->get(route('shop.search', ['q' => 'amazon']))->assertOk();
    }

    /** And the trading side of the panel is untouched by any of this. */
    public function test_the_panel_is_unaffected(): void
    {
        $this->hide();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('admin.products.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.marketplace.listings.index'))->assertOk();
    }

    // ------------------------------------------------------------ revealing

    /** Flipping the flag brings everything back, with nothing to migrate or restore. */
    public function test_everything_returns_when_the_flag_is_on(): void
    {
        config(['storefront.preview_modules' => true]);

        $this->get(route('shop.basket'))->assertOk();
        $this->get(route('shop.blog'))->assertOk();
        $this->get(route('shop.preorders'))->assertOk();
        $this->get(route('shop.gift-cards'))->assertOk();
    }

    /** The default is on, so development and tests always see the real application. */
    public function test_the_default_is_to_show_everything(): void
    {
        $this->assertTrue(config('storefront.preview_modules'));
    }
}
