<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Listing the catalogue to G2G at scale.
 *
 * The client asked on 10 Aug whether ~50k products would cause timeouts, stale
 * stock and delayed orders. On the G2G side it would have: listing one product made
 * three uncached calls and `G2GService` had no rate limiting at all, so a large run
 * was ~150,000 unthrottled requests and G2G would start rejecting partway through,
 * leaving half the catalogue updated.
 */
class G2GListingThroughputTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['key' => 'g2g_api_key', 'value' => 'key']);
        Settings::create(['key' => 'g2g_user_id', 'value' => 'user']);
        Settings::create(['key' => 'g2g_secret_key', 'value' => 'secret']);
    }

    /**
     * A G2GService whose network calls are replaced by a counter, so the test
     * measures how many times we would have gone out to G2G.
     */
    private function service(bool $succeed = true): G2GService
    {
        return new class($succeed) extends G2GService
        {
            public int $productCalls   = 0;
            public int $attributeCalls = 0;

            public function __construct(private bool $succeed)
            {
                parent::__construct();
            }

            // Only the network call is replaced. The caching and throttling under
            // test are the real ones.

            protected function fetchProducts(string $serviceId, string $brandId, ?string $categoryId = null, ?string $after = null)
            {
                $this->productCalls++;

                return $this->succeed
                    ? ['payload' => ['product_list' => [['product_id' => 'p1']]]]
                    : ['code' => 40001, 'message' => 'nope'];
            }

            protected function fetchProductAttributes(string $productId)
            {
                $this->attributeCalls++;

                return $this->succeed
                    ? ['payload' => ['attribute_group_list' => []]]
                    : ['code' => 40001, 'message' => 'nope'];
            }

            public function callThrottle(bool $priority = false): void
            {
                $this->throttle($priority);
            }
        };
    }

    // ------------------------------------------------------------- throttle

    /** There is a budget at all, which there was not before. */
    public function test_g2g_calls_are_rate_limited(): void
    {
        config(['services.g2g.requests_per_minute' => 8]);

        $service = $this->service();

        for ($i = 0; $i < $service->apiThrottle()->backgroundCeiling(); $i++) {
            $service->callThrottle();
        }

        $this->expectException(ApiRateLimitException::class);

        $service->callThrottle();
    }

    /**
     * The reserve applies to G2G too: a listing run that has used its share must
     * not stop the order webhook reading the store profile.
     */
    public function test_a_listing_run_cannot_starve_the_order_path(): void
    {
        config(['services.g2g.requests_per_minute' => 8]);

        $service = $this->service();

        try {
            for ($i = 0; $i < 50; $i++) {
                $service->callThrottle();
            }
        } catch (ApiRateLimitException) {
            // Expected: background work backs off.
        }

        // Must not throw.
        $service->callThrottle(priority: true);

        $this->assertTrue(true, 'A call the customer is waiting on still gets through');
    }

    /** Being throttled says how long to wait, so the caller can requeue itself. */
    public function test_the_refusal_says_how_long_to_wait(): void
    {
        config(['services.g2g.requests_per_minute' => 1]);

        $service = $this->service();

        try {
            $service->callThrottle();
            $service->callThrottle();
            $this->fail('Expected the throttle to refuse');
        } catch (ApiRateLimitException $e) {
            $this->assertGreaterThan(0, $e->retryAfterSeconds);
            $this->assertLessThanOrEqual(60, $e->retryAfterSeconds);
        }
    }

    /**
     * It must be catchable by the existing error handling around the G2G calls,
     * or adding a throttle turns a recoverable pause into an unhandled crash.
     */
    public function test_the_refusal_is_an_ordinary_exception(): void
    {
        $this->assertInstanceOf(\Exception::class, new ApiRateLimitException('g2g', 30));
    }

    // ---------------------------------------------------------------- cache

    /** The metadata lookups happen once, not once per product. */
    public function test_catalogue_metadata_is_fetched_once_and_reused(): void
    {
        $service = $this->service();

        for ($i = 0; $i < 25; $i++) {
            $service->products('svc-1', 'brand-1', 'cat-1');
            $service->productAttributes('product-1');
        }

        $this->assertSame(1, $service->productCalls, '25 products must not mean 25 lookups');
        $this->assertSame(1, $service->attributeCalls);
    }

    /** Different products still get their own answers. */
    public function test_the_cache_is_keyed_per_lookup(): void
    {
        $service = $this->service();

        $service->productAttributes('product-1');
        $service->productAttributes('product-2');
        $service->productAttributes('product-1');

        $this->assertSame(2, $service->attributeCalls);
    }

    /** Caching the metadata is what keeps the run inside the budget. */
    public function test_caching_keeps_a_large_run_within_the_rate_limit(): void
    {
        config(['services.g2g.requests_per_minute' => 60]);

        $service = $this->service();

        // 40 products through the same brand and product type, as a real run would
        // be. Uncached this was two lookups each and would blow the budget.
        for ($i = 0; $i < 40; $i++) {
            $service->products('svc-1', 'brand-1', 'cat-1');
            $service->productAttributes('product-1');
        }

        $this->assertSame(2, $service->apiThrottle()->used(), 'Only the first of each should reach G2G');
    }

    /** A flush makes the next call go out again, for when G2G changes something. */
    public function test_flushing_the_cache_forces_a_refetch(): void
    {
        $service = $this->service();

        $service->productAttributes('product-1');
        $this->assertSame(1, $service->attributeCalls);

        G2GService::flushG2GCache();

        $service->productAttributes('product-1');
        $this->assertSame(2, $service->attributeCalls);
    }

    /** A failed response is not remembered, or one bad minute becomes six hours. */
    public function test_a_failed_response_is_not_cached(): void
    {
        $service = $this->service(succeed: false);

        $service->productAttributes('product-1');
        $service->productAttributes('product-1');

        $this->assertSame(2, $service->attributeCalls, 'A failure must be retried, not cached');
    }
}
