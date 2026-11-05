<?php

namespace Tests\Feature;

use App\Models\G2GOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class G2GOfferReconcileCommandTest extends TestCase
{
    use RefreshDatabase;

    private function fakeG2GService(array $g2gOffers = []): void
    {
        $this->mock(G2GService::class, function ($mock) use ($g2gOffers) {
            // The command paginates via offers() with page and pageSize parameters
            // Default pageSize is 40 in the command
            // We'll return all offers on page 1, empty on subsequent pages
            // The actual API returns 'results' not 'offers'
            $mock->shouldReceive('offers')
                ->with(1, 40)
                ->andReturn(['payload' => ['results' => $g2gOffers]]);

            $mock->shouldReceive('offers')
                ->with(\Mockery::type('int'), 40, function ($page) { return $page > 1; })
                ->andReturn(['payload' => ['results' => []]]);
        });
    }

    public function test_reports_counts_and_id_diffs_correctly()
    {
        // Seed local offers: 2 services, 2 offers each
        $serviceA = 'service-a';
        $serviceB = 'service-b';

        // Create 2 offers for service A
        G2GOffer::factory()->create(['service_id' => $serviceA, 'offer_id' => 'local-A-1']);
        G2GOffer::factory()->create(['service_id' => $serviceA, 'offer_id' => 'local-A-2']);

        // Create 2 offers for service B
        G2GOffer::factory()->create(['service_id' => $serviceB, 'offer_id' => 'local-B-1']);
        G2GOffer::factory()->create(['service_id' => $serviceB, 'offer_id' => 'local-B-2']);

        // G2G offers: 3 offers (one matching local-A-1, one matching local-B-1, one G2G-only)
        $this->fakeG2GService([
            ['offer_id' => 'local-A-1', 'service_id' => 'service-a'],
            ['offer_id' => 'local-B-1', 'service_id' => 'service-b'],
            ['offer_id' => 'g2g-only-1', 'service_id' => 'service-c'],
        ]);

        $this->artisan('g2g:reconcile')
            ->expectsOutput('Local offers per service_id:')
            ->expectsOutput('  Total: 4')
            ->expectsOutput('G2G offers fetched: 3')
            ->expectsOutput('Local-only offer IDs (orphans): 2')
            ->expectsOutput('G2G-only offer IDs: 1')
            ->expectsOutput('Totals:')
            ->expectsOutput('  Local offers: 4')
            ->expectsOutput('  G2G offers fetched: 3')
            ->expectsOutput('  Local-only (orphans): 2')
            ->expectsOutput('  G2G-only: 1')
            ->assertExitCode(0);
    }

    public function test_when_sets_match_no_diff_reported()
    {
        // Local and G2G have identical offers
        G2GOffer::factory()->create(['offer_id' => 'offer-1', 'service_id' => 'service-a']);
        G2GOffer::factory()->create(['offer_id' => 'offer-2', 'service_id' => 'service-a']);

        $this->fakeG2GService([
            ['offer_id' => 'offer-1', 'service_id' => 'service-a'],
            ['offer_id' => 'offer-2', 'service_id' => 'service-a'],
        ]);

        $this->artisan('g2g:reconcile')
            ->expectsOutput('Local offers per service_id:')
            ->expectsOutput('  Total: 2')
            ->expectsOutput('G2G offers fetched: 2')
            ->expectsOutput('Local-only offer IDs (orphans): 0')
            ->expectsOutput('G2G-only offer IDs: 0')
            ->expectsOutput('Totals:')
            ->expectsOutput('  Local offers: 2')
            ->expectsOutput('  G2G offers fetched: 2')
            ->expectsOutput('  Local-only (orphans): 0')
            ->expectsOutput('  G2G-only: 0')
            ->assertExitCode(0);
    }

    public function test_exits_non_zero_when_fetch_fails()
    {
        // Mock G2GService to throw an exception
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('offers')
                ->andThrow(new \RuntimeException('G2G API error'));
        });

        $this->artisan('g2g:reconcile')
            ->expectsOutput('G2G API error on page 1: G2G API error')
            ->expectsOutput('INCOMPLETE - do not trust the diff')
            ->assertExitCode(1);
    }

    public function test_limits_printed_ids_when_limit_option_is_used()
    {
        // Create many local offers to ensure more than limit
        for ($i = 1; $i <= 20; $i++) {
            G2GOffer::factory()->create(['offer_id' => "local-$i", 'service_id' => 'svc']);
        }
        // G2G offers 5
        $g2gOffers = [];
        for ($i = 1; $i <= 5; $i++) {
            $g2gOffers[] = ['offer_id' => "offer-$i", 'service_id' => 'svc'];
        }
        $this->fakeG2GService($g2gOffers);

        $this->artisan('g2g:reconcile --limit 3')
            ->expectsOutput('Local offers per service_id:')
            ->expectsOutput('Local-only offer IDs (orphans): 20')
            ->expectsOutput('G2G-only offer IDs: 5')
            ->assertExitCode(0);
    }

    public function test_zero_g2g_offers_all_local_are_orphans()
    {
        // Create local offers but G2G returns empty
        G2GOffer::factory()->create(['offer_id' => 'local-1', 'service_id' => 'svc']);
        G2GOffer::factory()->create(['offer_id' => 'local-2', 'service_id' => 'svc']);
        G2GOffer::factory()->create(['offer_id' => 'local-3', 'service_id' => 'svc']);

        $this->fakeG2GService([]);

        $this->artisan('g2g:reconcile')
            ->expectsOutput('Local offers per service_id:')
            ->expectsOutput('  Total: 3')
            ->expectsOutput('G2G offers fetched: 0')
            ->expectsOutput('Local-only offer IDs (orphans): 3')
            ->expectsOutput('G2G-only offer IDs: 0')
            ->expectsOutput('Totals:')
            ->expectsOutput('  Local offers: 3')
            ->expectsOutput('  G2G offers fetched: 0')
            ->expectsOutput('  Local-only (orphans): 3')
            ->expectsOutput('  G2G-only: 0')
            ->assertExitCode(0);
    }

    public function test_g2g_api_returns_404_on_page_2_stops_pagination()
    {
        // First page has exactly 40 offers (== pageSize) to trigger pagination to page 2
        // Second page throws (treated as fetch failure)
        $callCount = 0;
        $this->mock(G2GService::class, function ($mock) use (&$callCount) {
            $mock->shouldReceive('offers')
                ->andReturnUsing(function ($page, $pageSize) use (&$callCount) {
                    $callCount++;
                    if ($callCount === 1) {
                        // Return exactly pageSize offers to trigger hasMore = true
                        $offers = [];
                        for ($i = 1; $i <= 40; $i++) {
                            $offers[] = ['offer_id' => "offer-$i", 'service_id' => 'svc'];
                        }
                        return ['payload' => ['results' => $offers]];
                    } elseif ($callCount === 2) {
                        throw new \Exception('G2G API returned 404');
                    }
                    return ['payload' => ['results' => []]];
                });
        });

        // Create local offers matching the first page
        for ($i = 1; $i <= 40; $i++) {
            G2GOffer::factory()->create(['offer_id' => "offer-$i", 'service_id' => 'svc']);
        }

        $this->artisan('g2g:reconcile')
            ->expectsOutput('G2G API error on page 2: G2G API returned 404')
            ->expectsOutput('INCOMPLETE - do not trust the diff')
            ->assertExitCode(1);
    }
}