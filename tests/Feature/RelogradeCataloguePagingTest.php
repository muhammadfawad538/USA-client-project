<?php

namespace Tests\Feature;

use App\Services\Suppliers\Connectors\RelogradeConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * How Relograde's catalogue is paged, and why it matters.
 *
 * Relograde accepts an `offset` parameter and silently ignores it, always answering
 * with page one. The connector sent `offset` and never `page`, so it re-read the
 * first hundred products of every brand for as long as it ran: any brand with more
 * than one page of stock was both truncated and unable to terminate, and the walk
 * only ever appeared to finish because small brands fit in a single page.
 *
 * Verified against the live API before writing this: offset=0, 2 and 4 all return
 * the same two products, while page=1, 2 and 3 return different ones.
 */
class RelogradeCataloguePagingTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.relograde.test';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();

        config([
            'services.relograde.url'     => self::API,
            'services.relograde.api_key' => 'test-key',
        ]);
    }

    private function connector(array $brands = ['amazon', 'apple']): RelogradeConnector
    {
        return new class($brands) extends RelogradeConnector
        {
            public function __construct(private array $brands) {}

            public function isConfigured(): bool { return true; }

            // Fixed, so a test is about paging rather than brand discovery.
            protected function brandSlugs(): array { return $this->brands; }
        };
    }

    /** A page of products, shaped like the real API returns. */
    private function page(array $slugs, int $page, int $pages): array
    {
        return [
            'data' => array_map(fn ($slug) => [
                'slug'              => $slug,
                'name'              => ucfirst($slug),
                'faceValueAmount'   => 5.0,
                'faceValueCurrency' => 'EUR',
                'isStocked'         => true,
                'redeemValue'       => 4.5,
                'brandSlug'         => 'amazon',
                'brandName'         => 'Amazon',
                'category'          => 'Gift Card',
            ], $slugs),
            'pagination' => ['total' => 4, 'page' => $page, 'limit' => 2, 'pages' => $pages],
        ];
    }

    /**
     * The bug itself: every page of a brand has to be read, not just the first.
     */
    public function test_every_page_of_a_brand_is_walked(): void
    {
        Http::fake([
            self::API.'/product?*page=1*' => Http::response($this->page(['amazon-de-eur-5', 'amazon-fr-eur-5'], 1, 2)),
            self::API.'/product?*page=2*' => Http::response($this->page(['amazon-es-eur-5', 'amazon-nl-eur-5'], 2, 2)),
        ]);

        $walked = iterator_to_array($this->connector(['amazon'])->getCatalog(['limit' => 2]), false);
        $skus   = array_map(fn ($p) => $p->supplierSku, $walked);

        $this->assertContains('amazon-es-eur-5', $skus, 'Page two must be read, not just page one');
        $this->assertSame(count($skus), count(array_unique($skus)), 'No product should be yielded twice');
    }

    /** It must ask by page. Sending offset is what produced the loop. */
    public function test_the_walk_pages_by_page_and_never_by_offset(): void
    {
        Http::fake([self::API.'/*' => Http::response($this->page(['amazon-de-eur-5'], 1, 1))]);

        iterator_to_array($this->connector()->getCatalog(['limit' => 2]), false);

        Http::assertSent(function ($request) {
            $query = $request->data();

            return array_key_exists('page', $query) && ! array_key_exists('offset', $query);
        });
    }

    /**
     * A brand whose total is an exact multiple of the page size must still stop.
     *
     * Inferring "there is more" from a full page is what never terminated once the
     * page it kept receiving was always the first one.
     */
    public function test_a_brand_that_fills_its_last_page_exactly_still_ends(): void
    {
        Http::fake([self::API.'/*' => Http::response($this->page(['a-1', 'a-2'], 1, 1))]);

        $walked = iterator_to_array($this->connector()->getCatalog(['limit' => 2]), false);

        // Two brands, one page each, two products per page.
        $this->assertCount(4, $walked);
    }

    /** A resume returns to the brand it stopped in, not to the first one. */
    public function test_a_resume_returns_to_the_brand_it_stopped_in(): void
    {
        Http::fake([self::API.'/*' => Http::response($this->page(['apple-1'], 1, 1))]);

        iterator_to_array($this->connector()->getCatalog(['limit' => 2, 'start_brand' => 1]), false);

        Http::assertSent(fn ($request) => ($request->data()['brandSlug'] ?? null) === 'apple');
        Http::assertNotSent(fn ($request) => ($request->data()['brandSlug'] ?? null) === 'amazon');
    }

    /** And it declares that it can, so the job is allowed to slice it. */
    public function test_the_connector_reports_that_it_can_resume(): void
    {
        $this->assertTrue($this->connector()->supportsResume());
    }
}
