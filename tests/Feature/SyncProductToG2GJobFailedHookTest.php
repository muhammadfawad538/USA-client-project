<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GProductMapping;
use App\Models\Product;
use App\Models\SyncLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * When the queue itself gives up on a job -- tries exhausted, retryUntil()
 * expired, a worker dying mid-reservation -- none of handle()'s own try/catch
 * ever runs. Laravel's failed() hook is the only thing that still fires, and
 * until now SyncProductToG2GJob didn't define one: the product was left
 * exactly as it was before the sync was ever attempted, with no SyncLog row
 * and no mapping status anywhere -- the exact shape of the silent
 * disappearance found for product 3818 in production data.
 */
class SyncProductToG2GJobFailedHookTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        return Product::create([
            'slug' => '7-days-to-die-steam-key-global',
            'name' => '7 Days to Die Steam Key GLOBAL',
        ]);
    }

    public function test_a_framework_level_failure_leaves_a_failed_sync_log(): void
    {
        $product = $this->product();

        (new SyncProductToG2GJob($product))->failed(
            new \Exception('SyncProductToG2GJob has been attempted too many times.')
        );

        $this->assertDatabaseHas('sync_logs', [
            'provider' => 'g2g',
            'entity'   => 'single_product_sync',
            'status'   => 'failed',
        ]);

        $log = SyncLog::where('entity', 'single_product_sync')->where('status', 'failed')->first();
        $this->assertNotNull($log);
        $this->assertSame($product->id, $log->payload['product_id']);
        $this->assertSame($product->name, $log->payload['product_name']);
        $this->assertStringContainsString('attempted too many times', $log->message);
    }

    public function test_a_framework_level_failure_marks_the_mapping_failed(): void
    {
        $product = $this->product();

        (new SyncProductToG2GJob($product))->failed(new \Exception('MaxAttemptsExceededException'));

        $this->assertDatabaseHas('g2g_product_mappings', [
            'product_id' => $product->id,
            'status'     => 'failed',
            'error'      => 'MaxAttemptsExceededException',
        ]);
    }

    /** The mapping row may not exist yet -- the job can fail this way before it is ever created. */
    public function test_it_is_safe_when_no_mapping_row_exists_yet(): void
    {
        $product = $this->product();

        $this->assertSame(0, G2GProductMapping::where('product_id', $product->id)->count());

        (new SyncProductToG2GJob($product))->failed(new \Exception('boom'));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertNotNull($mapping);
        $this->assertSame('failed', $mapping->status);
        $this->assertSame('boom', $mapping->error);
    }

    /** An existing mapping is updated in place, not duplicated. */
    public function test_it_updates_rather_than_duplicates_an_existing_mapping(): void
    {
        $product = $this->product();

        G2GProductMapping::create(['product_id' => $product->id, 'status' => 'pending']);

        (new SyncProductToG2GJob($product))->failed(new \Exception('queue gave up'));

        $this->assertSame(1, G2GProductMapping::where('product_id', $product->id)->count());
        $this->assertSame('failed', G2GProductMapping::where('product_id', $product->id)->value('status'));
    }
}
