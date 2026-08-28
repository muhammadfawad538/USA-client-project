<?php

namespace Tests\Feature;

use App\Models\ProductRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * "Ask us for something we do not stock", from the client's 28 Aug brief.
 *
 * Deliberately open to anyone: somebody who cannot find what they came for is the
 * person least likely to make an account first. That means it has to be throttled
 * instead, because it writes to a table staff read.
 */
class ProductRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('product-request:127.0.0.1');
    }

    public function test_the_form_is_reachable_without_signing_in(): void
    {
        $this->get(route('shop.request-product'))
            ->assertOk()
            ->assertSee('Cannot find it?');
    }

    public function test_a_request_is_recorded(): void
    {
        $this->post(route('shop.request-product.store'), [
            'product'  => 'Hollow Knight: Silksong',
            'platform' => 'Steam',
            'region'   => 'United Kingdom',
            'email'    => 'someone@example.com',
        ])->assertRedirect(route('shop.request-product'));

        $this->assertDatabaseHas('product_requests', [
            'product' => 'Hollow Knight: Silksong',
            'status'  => 'new',
        ]);
    }

    /** An address is optional. Demanding one loses the request. */
    public function test_an_email_is_not_required(): void
    {
        $this->post(route('shop.request-product.store'), ['product' => 'Some game'])
            ->assertRedirect();

        $this->assertDatabaseHas('product_requests', ['product' => 'Some game', 'email' => null]);
    }

    public function test_the_product_is_required(): void
    {
        $this->post(route('shop.request-product.store'), ['product' => ''])
            ->assertSessionHasErrors('product');

        $this->assertSame(0, ProductRequest::count());
    }

    /** Open forms get abused, so the sixth attempt in ten minutes is refused. */
    public function test_a_flood_of_requests_is_throttled(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post(route('shop.request-product.store'), ['product' => 'Game '.$i]);
        }

        $this->post(route('shop.request-product.store'), ['product' => 'One too many'])
            ->assertSessionHasErrors('product');

        $this->assertSame(5, ProductRequest::count());
    }

    /** The confirmation survives the redirect, so a refresh cannot submit twice. */
    public function test_the_confirmation_names_what_was_asked_for(): void
    {
        $this->post(route('shop.request-product.store'), ['product' => 'Silksong'])
            ->assertSessionHas('requested', 'Silksong');
    }

    public function test_the_footer_links_to_it(): void
    {
        $this->get(route('shop.home'))
            ->assertOk()
            ->assertSee(route('shop.request-product'));
    }

    // ------------------------------------------------------------- dashboard

    public function test_staff_can_see_the_requests(): void
    {
        ProductRequest::create(['product' => 'Silksong', 'status' => 'new']);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.product-requests.index'))
            ->assertOk()
            ->assertSee('Silksong');
    }

    public function test_staff_can_move_a_request_along(): void
    {
        $request = ProductRequest::create(['product' => 'Silksong', 'status' => 'new']);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.product-requests.update', $request), ['status' => 'sourcing'])
            ->assertOk();

        $this->assertSame('sourcing', $request->fresh()->status);
    }

    /** A status the system does not know is refused rather than stored. */
    public function test_an_unknown_status_is_rejected(): void
    {
        $request = ProductRequest::create(['product' => 'Silksong', 'status' => 'new']);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.product-requests.update', $request), ['status' => 'nonsense'])
            ->assertSessionHasErrors('status');

        $this->assertSame('new', $request->fresh()->status);
    }

    public function test_the_dashboard_screen_needs_a_login(): void
    {
        $this->get(route('admin.product-requests.index'))->assertRedirect();
    }
}
