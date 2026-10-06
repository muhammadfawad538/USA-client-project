<?php

namespace App\Jobs;

use App\Events\G2GServiceSyncEvent;
use App\Models\G2GCategory;
use App\Models\G2GService as ServiceModel;
use App\Models\SyncLog;
use App\Services\G2GService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessG2GServicesSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = 15;

    public function __construct()
    {
        // Bulk catalogue metadata, kept off the priority queue so it never makes
        // a manual single-product push (g2g-priority) wait behind it.
        $this->onQueue('g2g-bulk');
    }

    /**
     * Execute the job.
     */
    public function handle(G2GService $g2g): void
    {
        $syncLog = null;

        try {
            event(new G2GServiceSyncEvent('running', 'G2G Services sync started...'));

            $syncLog = SyncLog::create([
                'provider' => 'g2g',
                'type' => 'import',
                'entity' => 'services_sync',
                'status' => 'running',
                'started_at' => now(),
            ]);

            $response = $g2g->services();

            if (isset($response['code']) && $response['code'] != 20000001) {
                throw new Exception('G2G API returned error code: '.($response['code'] ?? 'Unknown'));
            }

            if (! isset($response['payload']['service_list'])) {
                throw new Exception('Invalid G2G API response payload structure.');
            }

            $services = $response['payload']['service_list'];

            $upsertServicesData = [];
            $upsertCategoriesData = [];
            $activeServiceIds = [];
            $activeCategoryIds = [];

            foreach ($services as $service) {
                $serviceId = trim($service['service_id'] ?? '');
                $serviceName = trim($service['service_name'] ?? '');

                if (empty($serviceId)) {
                    continue;
                }

                $upsertServicesData[] = [
                    'service_id' => $serviceId,
                    'service_name' => $serviceName,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $activeServiceIds[] = $serviceId;

                if (isset($service['categories']) && is_array($service['categories'])) {
                    foreach ($service['categories'] as $category) {
                        $categoryName = trim($category['category_name'] ?? '');

                        if (empty($categoryName)) {
                            continue;
                        }

                        if (! empty($category['category_id'])) {
                            $mainCatId = trim($category['category_id']);
                        } else {
                            $mainCatId = 'virtual_'.md5(strtolower($serviceId.'_'.$categoryName));
                        }

                        $upsertCategoriesData[] = [
                            'category_id' => $mainCatId,
                            'service_id' => $serviceId,
                            'category_name' => $categoryName,
                            'parent_id' => null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];

                        $activeCategoryIds[] = $mainCatId;

                        if (isset($category['sub_categories']) && is_array($category['sub_categories'])) {
                            foreach ($category['sub_categories'] as $subCategory) {
                                $subCategoryName = trim($subCategory['category_name'] ?? '');

                                if (empty($subCategoryName)) {
                                    continue;
                                }

                                if (! empty($subCategory['category_id'])) {
                                    $subCatId = trim($subCategory['category_id']);
                                } else {
                                    $subCatId = 'virtual_'.md5(strtolower($serviceId.'_'.$categoryName.'_'.$subCategoryName));
                                }

                                $upsertCategoriesData[] = [
                                    'category_id' => $subCatId,
                                    'service_id' => $serviceId,
                                    'category_name' => $subCategoryName,
                                    'parent_id' => $mainCatId,
                                    'created_at' => now(),
                                    'updated_at' => now(),
                                ];

                                $activeCategoryIds[] = $subCatId;
                            }
                        }
                    }
                }
            }

            $upsertCategoriesData = collect($upsertCategoriesData)
                ->unique('category_id')
                ->values()
                ->toArray();

            $activeCategoryIds = array_unique($activeCategoryIds);

            if (! empty($upsertServicesData)) {
                ServiceModel::upsert($upsertServicesData, ['service_id'], ['service_name', 'updated_at']);
            }

            if (! empty($upsertCategoriesData)) {
                G2GCategory::upsert($upsertCategoriesData, ['category_id'], ['service_id', 'category_name', 'parent_id', 'updated_at']);
            }

            G2GCategory::query()->whereNotIn('category_id', $activeCategoryIds)->delete();

            $syncLog->update([
                'status' => 'success',
                'total_count' => count($upsertServicesData),
                'completed_at' => now(),
                'message' => 'G2G services and categories sync completed successfully',
            ]);

            event(new G2GServiceSyncEvent('success', 'G2G Services imported successfully!'));

        } catch (Exception $e) {
            if ($syncLog) {
                $syncLog->update([
                    'status' => 'failed',
                    'completed_at' => now(),
                    'message' => $e->getMessage(),
                ]);
            }

            event(new G2GServiceSyncEvent('failed', 'G2G Services sync failed: '.$e->getMessage()));
            $this->release($this->backoff);
        }
    }
}
