<?php

namespace Tests\Feature;

use App\Models\StoreBanner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The rotating banner, from the client's 28 Aug brief.
 *
 * Two things have to hold. It must only ever show what is genuinely running, since
 * a banner advertising a finished offer promises something we will not honour. And
 * the client has to be able to change it without a deploy, which is the entire
 * reason it is not hard coded.
 */
class StoreBannerTest extends TestCase
{
    use RefreshDatabase;

    private function banner(array $attributes = []): StoreBanner
    {
        return StoreBanner::create(array_merge([
            'placement' => StoreBanner::PLACEMENT_TOP,
            'headline'  => 'Half price weekend',
            'is_active' => true,
        ], $attributes));
    }

    public function test_a_running_banner_shows_on_the_shop(): void
    {
        $this->banner(['headline' => 'Half price weekend']);

        $this->get(route('shop.home'))->assertOk()->assertSee('Half price weekend');
    }

    public function test_a_switched_off_banner_does_not_show(): void
    {
        $this->banner(['headline' => 'Not ready yet', 'is_active' => false]);

        $this->get(route('shop.home'))->assertOk()->assertDontSee('Not ready yet');
    }

    /** The reason it runs in a window at all. */
    public function test_a_finished_banner_does_not_show(): void
    {
        $this->banner([
            'headline'  => 'Last weekend only',
            'starts_at' => now()->subDays(10),
            'ends_at'   => now()->subDay(),
        ]);

        $this->get(route('shop.home'))->assertOk()->assertDontSee('Last weekend only');
    }

    public function test_a_banner_that_has_not_started_does_not_show(): void
    {
        $this->banner(['headline' => 'Next month', 'starts_at' => now()->addWeek()]);

        $this->get(route('shop.home'))->assertOk()->assertDontSee('Next month');
    }

    /** With nothing to show, the shop renders no banner rather than an empty bar. */
    public function test_no_banners_means_no_banner_markup(): void
    {
        $this->get(route('shop.home'))->assertOk()->assertDontSee('dv-banner-slide', false);
    }

    /** One slide needs no rotation, and so gets no rotation attribute. */
    public function test_a_single_slide_does_not_rotate(): void
    {
        $this->banner();

        $this->get(route('shop.home'))->assertOk()->assertDontSee('data-rotate', false);
    }

    public function test_several_slides_rotate_at_the_configured_speed(): void
    {
        config(['storefront.banner.seconds_per_slide' => 9]);

        $this->banner(['headline' => 'One', 'sort_order' => 1]);
        $this->banner(['headline' => 'Two', 'sort_order' => 2]);

        $this->get(route('shop.home'))->assertOk()->assertSee('data-rotate="9000"', false);
    }

    /** Order is the client's to decide, not whichever was typed first. */
    public function test_slides_follow_the_order_the_client_set(): void
    {
        $this->banner(['headline' => 'Second', 'sort_order' => 2]);
        $this->banner(['headline' => 'First', 'sort_order' => 1]);

        $order = StoreBanner::running()->for(StoreBanner::PLACEMENT_TOP)->pluck('headline')->all();

        $this->assertSame(['First', 'Second'], $order);
    }

    /** A gift card slide is not shown across the whole shop. */
    public function test_placement_keeps_the_two_banners_apart(): void
    {
        $this->banner(['headline' => 'Gift card offer', 'placement' => StoreBanner::PLACEMENT_GIFT_CARDS]);

        $this->get(route('shop.home'))->assertOk()->assertDontSee('Gift card offer');
    }

    // ------------------------------------------------------------- dashboard

    public function test_staff_can_add_a_slide(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.banners.store'), [
                'placement' => StoreBanner::PLACEMENT_TOP,
                'headline'  => 'New spotlight',
                'is_active' => 1,
            ])->assertRedirect();

        $this->assertDatabaseHas('store_banners', ['headline' => 'New spotlight']);
    }

    /** An unchecked box sends nothing, so absence has to mean off. */
    public function test_leaving_the_live_box_unticked_switches_it_off(): void
    {
        $banner = $this->banner();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->put(route('admin.banners.update', $banner), [
                'placement' => StoreBanner::PLACEMENT_TOP,
                'headline'  => 'Half price weekend',
            ])->assertRedirect();

        $this->assertFalse($banner->fresh()->is_active);
    }

    public function test_an_end_before_the_start_is_refused(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.banners.store'), [
                'placement' => StoreBanner::PLACEMENT_TOP,
                'headline'  => 'Backwards',
                'starts_at' => now()->addWeek()->toDateTimeString(),
                'ends_at'   => now()->toDateTimeString(),
            ])->assertSessionHasErrors('ends_at');
    }

    /** The gift card banner appears on the card shelves and nowhere else. */
    public function test_the_gift_card_banner_shows_on_the_card_shelves(): void
    {
        $this->banner([
            'headline'  => 'Top gift card brands',
            'placement' => StoreBanner::PLACEMENT_GIFT_CARDS,
        ]);

        $this->get(route('shop.category', 'gift_cards'))->assertOk()->assertSee('Top gift card brands');
        $this->get(route('shop.category', 'game_keys'))->assertOk()->assertDontSee('Top gift card brands');
    }

    public function test_the_screen_needs_a_login(): void
    {
        $this->get(route('admin.banners.index'))->assertRedirect();
    }
}
