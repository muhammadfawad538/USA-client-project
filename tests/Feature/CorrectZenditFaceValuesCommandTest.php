<?php

namespace Tests\Feature;

use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Data\SupplierProductData;
use App\Services\Suppliers\Exceptions\SupplierRateLimitException;
use App\Services\Suppliers\SupplierRegistry;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * catalog:correct-zendit-face-values.
 *
 * The bug this exists for: face_value_amount/currency are only ever written
 * inside Product::firstOrCreate()'s create array (SyncSupplierCatalogJob), so
 * a Zendit row synced before commit 1320109 (which switched face value from
 * `price` to `sendBenefits`) keeps its stale value forever, however many
 * times it re-syncs. A plain re-sync cannot fix it either: unified_key bakes
 * the face value into a card's identity, so a corrected value computes a
 * different key and firstOrCreate() would create a second row rather than
 * update the first, orphaning any G2GProductMapping/MarketplaceListing that
 * pointed at the original.
 *
 * These tests seed a Product exactly as the sync job would have left it
 * pre-fix, then run the command against a fake connector standing in for
 * Zendit's live API.
 */
class CorrectZenditFaceValuesCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A fake Zendit whose getProductById() is driven by a sku => value map.
     *
     * A value may be a SupplierProductData, null, or a callable — a callable
     * is invoked fresh on every call, so a test can throw on the first call
     * and return real data on a retry, exactly like the real throttle does.
     */
    private function connector(array $byId, bool $configured = true): SupplierConnector
    {
        return new class($byId, $configured) implements SupplierConnector
        {
            public function __construct(private array $byId, private bool $configured)
            {
            }

            public function key(): string { return 'zendit'; }
            public function displayName(): string { return 'Zendit'; }
            public function isConfigured(): bool { return $this->configured; }
            public function getCatalog(array $filters = []): iterable { return []; }
            public function getProductById(string $supplierSku): ?SupplierProductData
            {
                $value = $this->byId[$supplierSku] ?? null;

                return is_callable($value) ? $value() : $value;
            }
            public function checkBalance(): array { return []; }
            public function getInvoices(CarbonInterface $a, CarbonInterface $b): array { return []; }
            public function placeOrder(string $s, int $q, string $k, array $c = []): SupplierOrderResult
            {
                return SupplierOrderResult::failed('not used');
            }
        };
    }

    /** A Zendit product exactly as SyncSupplierCatalogJob would have left it before the fix: face value from `price`. */
    private function staleProduct(array $o = []): Product
    {
        $brand  = $o['brand'] ?? 'adidas';
        $region = $o['region'] ?? 'AT';
        $amount = $o['amount'] ?? 6.50;
        $currency = $o['currency'] ?? 'USD';

        $product = Product::create([
            'slug'                => $o['slug'] ?? 'adidas-gift-card-'.$amount,
            'unified_key'         => Product::keyFor($brand, $region, null, $amount, $currency),
            'name'                => $o['name'] ?? 'Adidas Gift Card - '.number_format($amount, 2).' '.$currency,
            'brand_slug'          => $brand,
            'brand_name'          => ucfirst($brand),
            'region_code'         => $region,
            'store_category'      => 'gift_cards',
            'category'            => 'Gift Card',
            'face_value_amount'   => $amount,
            'face_value_currency' => $currency,
            'is_edited'           => $o['is_edited'] ?? false,
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'zendit',
            'supplier_sku'    => $o['sku'] ?? 'sku-adidas-1',
            'cost_price'      => 5.90,
            'currency'        => 'USD',
            'stock_available' => true,
            'stock_quantity'  => 10,
        ]);

        return $product;
    }

    private function runCommand(SupplierConnector $connector, bool $dryRun = false): void
    {
        $this->app->instance(SupplierRegistry::class, new SupplierRegistry([$connector]));

        $this->artisan('catalog:correct-zendit-face-values'.($dryRun ? ' --dry-run' : ''))
            ->assertSuccessful();
    }

    public function test_it_updates_an_existing_products_stale_face_value_in_place(): void
    {
        $product = $this->staleProduct(['sku' => 'sku-adidas-1', 'amount' => 6.50, 'currency' => 'USD']);
        $offer   = SupplierProductOffer::where('product_id', $product->id)->first();

        $mapping = G2GProductMapping::create([
            'product_id'     => $product->id,
            'g2g_product_id' => 'g2g-adidas-1',
            'status'         => 'synced',
        ]);

        $listing = MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
            'status'      => MarketplaceListing::STATUS_LISTED,
        ]);

        $this->runCommand($this->connector([
            'sku-adidas-1' => new SupplierProductData(
                supplierSku: 'sku-adidas-1',
                name: 'Adidas Gift Card',
                costPrice: 5.90,
                currency: 'USD',
                faceValue: 5.00,
                faceValueCurrency: 'EUR',
            ),
        ]));

        $product->refresh();

        $this->assertSame(1, Product::count(), 'Must update in place, not duplicate');
        $this->assertSame(5.0, (float) $product->face_value_amount);
        $this->assertSame('EUR', $product->face_value_currency);
        $this->assertStringContainsString('5 EUR', $product->name);

        // The point of the whole exercise: every relationship still resolves
        // to the same row, by the same id, with nothing repointed.
        $this->assertSame($product->id, $offer->fresh()->product_id);
        $this->assertSame($product->id, $mapping->fresh()->product_id);
        $this->assertSame($product->id, $listing->fresh()->product_id);
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $product = $this->staleProduct(['sku' => 'sku-adidas-1', 'amount' => 6.50, 'currency' => 'USD']);

        $this->runCommand($this->connector([
            'sku-adidas-1' => new SupplierProductData(
                supplierSku: 'sku-adidas-1',
                name: 'Adidas Gift Card',
                costPrice: 5.90,
                currency: 'USD',
                faceValue: 5.00,
                faceValueCurrency: 'EUR',
            ),
        ]), dryRun: true);

        $product->refresh();

        $this->assertSame(6.5, (float) $product->face_value_amount);
        $this->assertSame('USD', $product->face_value_currency);
    }

    public function test_a_manually_edited_product_is_left_alone(): void
    {
        $product = $this->staleProduct([
            'sku' => 'sku-adidas-1', 'amount' => 6.50, 'currency' => 'USD', 'is_edited' => true,
        ]);

        $this->runCommand($this->connector([
            'sku-adidas-1' => new SupplierProductData(
                supplierSku: 'sku-adidas-1',
                name: 'Adidas Gift Card',
                costPrice: 5.90,
                currency: 'USD',
                faceValue: 5.00,
                faceValueCurrency: 'EUR',
            ),
        ]));

        $product->refresh();

        $this->assertSame(6.5, (float) $product->face_value_amount);
        $this->assertSame('USD', $product->face_value_currency);
    }

    public function test_a_product_already_matching_the_live_value_is_left_alone(): void
    {
        $product = $this->staleProduct(['sku' => 'sku-adidas-1', 'amount' => 5.00, 'currency' => 'EUR']);
        $originalKey = $product->unified_key;

        $this->runCommand($this->connector([
            'sku-adidas-1' => new SupplierProductData(
                supplierSku: 'sku-adidas-1',
                name: 'Adidas Gift Card',
                costPrice: 5.90,
                currency: 'USD',
                faceValue: 5.00,
                faceValueCurrency: 'EUR',
            ),
        ]));

        $product->refresh();

        $this->assertSame($originalKey, $product->unified_key);
    }

    /**
     * The corrected identity already belongs to a different product. Merging
     * two rows' offers/mappings/listings is a human decision, so the command
     * must skip this one rather than silently overwrite unified_key onto a
     * key another row already owns.
     */
    public function test_a_collision_with_another_product_is_skipped(): void
    {
        $stale = $this->staleProduct(['sku' => 'sku-adidas-1', 'amount' => 6.50, 'currency' => 'USD']);

        // Another, unrelated product already sits at the identity this
        // correction would compute.
        Product::create([
            'slug'                => 'adidas-gift-card-5-eur-existing',
            'unified_key'         => Product::keyFor('adidas', 'AT', null, 5.00, 'EUR'),
            'name'                => 'Adidas Gift Card - 5 EUR',
            'brand_slug'          => 'adidas',
            'brand_name'          => 'Adidas',
            'region_code'         => 'AT',
            'store_category'      => 'gift_cards',
            'category'            => 'Gift Card',
            'face_value_amount'   => 5.00,
            'face_value_currency' => 'EUR',
            'is_edited'           => false,
        ]);

        $this->runCommand($this->connector([
            'sku-adidas-1' => new SupplierProductData(
                supplierSku: 'sku-adidas-1',
                name: 'Adidas Gift Card',
                costPrice: 5.90,
                currency: 'USD',
                faceValue: 5.00,
                faceValueCurrency: 'EUR',
            ),
        ]));

        $stale->refresh();

        $this->assertSame(2, Product::count());
        $this->assertSame(6.5, (float) $stale->face_value_amount, 'Left untouched rather than merged');
    }

    /**
     * The client's own report: a dry-run died 17/1591 products in on a live
     * SupplierRateLimitException. The fix waits out retry_after and resumes
     * the *same* product — nothing is skipped and nothing restarts from the
     * top of the chunk.
     */
    public function test_a_rate_limit_pause_waits_and_resumes_at_the_current_product(): void
    {
        $a = $this->staleProduct([
            'sku' => 'sku-a', 'slug' => 'a-card', 'brand' => 'adidas', 'amount' => 6.50, 'currency' => 'USD',
        ]);
        $b = $this->staleProduct([
            'sku' => 'sku-b', 'slug' => 'b-card', 'brand' => 'nike', 'amount' => 6.50, 'currency' => 'USD',
        ]);

        $attempts = 0;

        // A real, short retry_after: proves the command actually waits
        // (elapsed >= it) rather than swallowing the exception or retrying
        // immediately, without making the test slow.
        $retryAfter = 1;
        $startedAt  = microtime(true);

        $this->runCommand($this->connector([
            // Rate-limited on the first call, exactly like the real throttle,
            // then succeeds on the retry the command must make itself.
            'sku-a' => function () use (&$attempts, $retryAfter) {
                $attempts++;

                if ($attempts === 1) {
                    throw new SupplierRateLimitException('zendit', $retryAfter);
                }

                return new SupplierProductData(
                    supplierSku: 'sku-a',
                    name: 'Adidas Gift Card',
                    costPrice: 5.90,
                    currency: 'USD',
                    faceValue: 5.00,
                    faceValueCurrency: 'EUR',
                );
            },
            'sku-b' => new SupplierProductData(
                supplierSku: 'sku-b',
                name: 'Nike Gift Card',
                costPrice: 5.90,
                currency: 'USD',
                faceValue: 5.00,
                faceValueCurrency: 'EUR',
            ),
        ]));

        $elapsed = microtime(true) - $startedAt;

        $a->refresh();
        $b->refresh();

        $this->assertSame(2, $attempts, 'Retried the same sku rather than giving up on it');
        $this->assertGreaterThanOrEqual($retryAfter, $elapsed, 'Must actually wait out retry_after, not skip or retry immediately');
        $this->assertSame(5.0, (float) $a->face_value_amount, 'The rate-limited product was still corrected, not skipped');
        $this->assertSame('EUR', $a->face_value_currency);
        $this->assertSame(5.0, (float) $b->face_value_amount, 'The next product was reached too, not lost by restarting the run');
    }
}
