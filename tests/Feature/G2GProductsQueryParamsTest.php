<?php

namespace Tests\Feature;

use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The exact defect behind "G2G returned no candidate products to match against"
 * for Amazon.com.tr and every other brand the client reported: fetchProducts()
 * used to send brand_id= and service_id= as blank query parameters whenever a
 * caller left them empty, rather than omitting them. A blank filter is not "no
 * filter" to G2G's API -- it matches nothing -- so every fallback tier in
 * lookupG2GProductId() that was meant to drop the brand/service constraint and
 * search by category alone silently returned zero candidates instead.
 */
class G2GProductsQueryParamsTest extends TestCase
{
    use RefreshDatabase;

    private function exposedParams(string $serviceId, string $brandId, ?string $categoryId = null, ?string $after = null): array
    {
        $service = new class extends G2GService
        {
            public function __construct()
            {
                parent::__construct();
            }

            public function expose(string $serviceId, string $brandId, ?string $categoryId, ?string $after): array
            {
                return $this->productsQueryParams($serviceId, $brandId, $categoryId, $after);
            }
        };

        return $service->expose($serviceId, $brandId, $categoryId, $after);
    }

    /** Category alone: the fallback tier this exact bug broke. */
    public function test_empty_brand_and_service_are_omitted_not_sent_blank(): void
    {
        $params = $this->exposedParams('', '', 'cat-gift-cards');

        $this->assertArrayNotHasKey('brand_id', $params);
        $this->assertArrayNotHasKey('service_id', $params);
        $this->assertSame('cat-gift-cards', $params['category_id']);
    }

    /** Brand and category, no service: the middle fallback tier. */
    public function test_empty_service_alone_is_omitted(): void
    {
        $params = $this->exposedParams('', 'brand-1', 'cat-1');

        $this->assertArrayNotHasKey('service_id', $params);
        $this->assertSame('brand-1', $params['brand_id']);
        $this->assertSame('cat-1', $params['category_id']);
    }

    /** Every filter present is still sent. */
    public function test_all_three_filters_are_sent_when_all_are_given(): void
    {
        $params = $this->exposedParams('svc-1', 'brand-1', 'cat-1', 'cursor-1');

        $this->assertSame('svc-1', $params['service_id']);
        $this->assertSame('brand-1', $params['brand_id']);
        $this->assertSame('cat-1', $params['category_id']);
        $this->assertSame('cursor-1', $params['after']);
    }

    /** Nothing given at all: an empty request, not a request full of blank filters. */
    public function test_no_filters_given_produces_no_params(): void
    {
        $params = $this->exposedParams('', '', null);

        $this->assertSame([], $params);
    }
}
