<?php

namespace App\Jobs;

use Throwable;
use App\Models\Brand;
use App\Models\SyncLog;
use App\Events\BrandSyncEvent;
use Illuminate\Bus\Queueable;
use App\Services\RelogradeService;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class ImportRelogradeBrandsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 300;

    public function handle(RelogradeService $service): void
    {
        $created = 0;
        $updated = 0;
        $failed = 0;

        $createdBrands = [];
        $updatedBrands = [];
        $failedBrands = [];
        $startedAt = now();

        event(new BrandSyncEvent('running', 'Brand import has been initialized...'));

        $syncLog = SyncLog::create([
            'provider'      => 'relograde',
            'type'          => 'import',
            'entity'        => 'brand_sync',
            'status'        => 'running',
            'started_at'    => $startedAt,
        ]);

        try {
            $response = $service->getBrands();

            if (!$response['success']) {
                $syncLog->update([
                    'status'       => 'failed',
                    'completed_at' => now(),
                    'message'      => 'Relograde API request failed',
                ]);
                event(new BrandSyncEvent('failed', 'Relograde API request failed.'));
                return;
            }

            $brands = $response['data']['data'] ?? [];

            foreach ($brands as $brandData) {
                try {
                    $syncLog->refresh();
                    if ($syncLog->stop_requested || $syncLog->status === 'stopped') {
                        $syncLog->update([
                            'status'       => 'stopped',
                            'completed_at' => now(),
                            'message'      => 'Import stopped by user'
                        ]);
                        event(new BrandSyncEvent('stopped', 'Brand import successfully halted.'));
                        return;
                    }

                    $existingBrand = Brand::where('slug', $brandData['slug'])->first();

                    $brand = Brand::updateOrCreate(
                        ['slug' => $brandData['slug']],
                        ['name' => $brandData['brandName']]
                    );

                    if (!$existingBrand) {
                        $created++;
                        $createdBrands[] = ['id' => $brand->id, 'slug' => $brand->slug, 'name' => $brand->name];
                    } else {
                        $updated++;
                        $updatedBrands[] = ['id' => $brand->id, 'slug' => $brand->slug, 'name' => $brand->name];
                    }
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                    $failedBrands[] = [
                        'slug'  => $brandData['slug'] ?? null,
                        'name'  => $brandData['brandName'] ?? null,
                        'error' => $e->getMessage(),
                    ];
                }
            }

            $syncLog->update([
                'status'        => $failed > 0 ? 'failed' : 'success',
                'total_count'   => count($brands),
                'created_count' => $created,
                'updated_count' => $updated,
                'failed_count'  => $failed,
                'completed_at'  => now(),
                'message'       => 'Relograde brand import completed',
                'payload'       => [
                    'created_brands' => $createdBrands,
                    'updated_brands' => $updatedBrands,
                    'failed_brands'  => $failedBrands,
                ],
            ]);

            event(new BrandSyncEvent('success', 'Brand import completed successfully!'));

        } catch (Throwable $e) {
            report($e);
            $syncLog->update([
                'status'       => 'failed',
                'completed_at' => now(),
                'message'      => $e->getMessage(),
            ]);
            event(new BrandSyncEvent('failed', 'Critical error: ' . $e->getMessage()));
        }
    }
}