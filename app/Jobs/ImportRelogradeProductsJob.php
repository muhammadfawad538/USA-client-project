<?php

namespace App\Jobs;

use Throwable;
use App\Models\Brand;
use App\Models\Product;
use App\Models\SyncLog;
use App\Events\ProductSyncEvent;
use Illuminate\Bus\Queueable;
use App\Services\RelogradeService;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class ImportRelogradeProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;
    public int $tries = 1;

    public function handle(RelogradeService $service): void
    {
        $totalImported = 0;
        $totalUpdated = 0;
        $totalSkipped = 0;
        $totalFailed = 0;

        $createdProducts = [];
        $updatedProducts = [];
        $skippedProducts = [];
        $failedProducts = [];
        $activeSlugs = [];

        event(new ProductSyncEvent('running', 'Product import has been initialized...'));

        $syncLog = SyncLog::create([
            'provider'   => 'relograde',
            'type'       => 'import',
            'entity'     => 'product_sync',
            'status'     => 'running',
            'started_at' => now(),
        ]);

        Product::query()->update(['sync_seen' => 0]);

        try {
            Brand::chunkById(100, function ($brands) use ($service, $syncLog, &$totalImported, &$totalUpdated, &$totalSkipped, &$totalFailed, &$createdProducts, &$updatedProducts, &$skippedProducts, &$failedProducts, &$activeSlugs) {
                foreach ($brands as $brand) {
                    try {
                        $offset = 0;
                        $limit = 100;

                        $syncLog->refresh();
                        if ($syncLog->stop_requested || $syncLog->status === 'stopped') {
                            $syncLog->update([
                                'status'       => 'stopped',
                                'completed_at' => now(),
                                'message'      => 'Import stopped by user'
                            ]);
                            event(new ProductSyncEvent('stopped', 'Product import successfully halted.'));
                            return false; 
                        }

                        do {
                            $response = $service->getProducts($brand->slug, $limit, $offset);

                            if (!$response['success']) {
                                $totalFailed++;
                                $failedProducts[] = [
                                    'brand' => $brand->slug,
                                    'error' => 'API request failed',
                                ];
                                break;
                            }

                            $products = $response['data']['data'] ?? [];

                            if (empty($products)) {
                                break;
                            }

                            foreach ($products as $item) {
                                try {
                                    $activeSlugs[] = $item['slug'];
                                    
                                    $productData = [
                                        'brand_id'                             => $brand->id,
                                        'name'                                 => $item['name'] ?? null,
                                        'brand_slug'                           => $item['brandSlug'] ?? null,
                                        'brand_name'                           => $item['brandName'] ?? null,
                                        'category'                             => $item['category'] ?? null,
                                        'redeem_type'                          => $item['redeemType'] ?? null,
                                        'retail_value'                         => $item['faceValueAmount'] ?? $item['faceValueMin'] ?? null,
                                        'price_currency'                       => $item['priceCurrency'] ?? $item['faceValueCurrency'] ?? null,
                                        'is_available'                         => $item['isStocked'] ?? false,
                                        'is_selectable_value'                  => $item['isVariableProduct'] ?? false,

                                        'face_value_amount'                    => $item['faceValueAmount'] ?? null,
                                        'face_value_currency'                  => $item['faceValueCurrency'] ?? null,
                                        'face_value_min'                       => $item['faceValueMin'] ?? null,
                                        'face_value_max'                       => $item['faceValueMax'] ?? null,
                                        'face_value_min_in_payment_currency'   => $item['faceValueMinInPaymentCurrency'] ?? null,
                                        'face_value_max_in_payment_currency'   => $item['faceValueMaxInPaymentCurrency'] ?? null,
                                        'is_stocked'                           => $item['isStocked'] ?? false,
                                        'price_amount'                         => $item['priceAmount'] ?? null,
                                        'price_amount_in_payment_currency'     => $item['priceAmountInPaymentCurrency'] ?? null,
                                        'payment_currency'                     => $item['paymentCurrency'] ?? null,
                                        'price_incl_vat'                       => $item['priceInclVat'] ?? null,
                                        'price_incl_vat_in_payment_currency'   => $item['priceInclVatInPaymentCurrency'] ?? null,
                                        'vat_amount'                           => $item['vatAmount'] ?? null,
                                        'vat_amount_in_payment_currency'       => $item['vatAmountInPaymentCurrency'] ?? null,
                                        'fee_variable'                         => $item['feeVariable'] ?? null,
                                        'fee_fixed'                            => $item['feeFixed'] ?? null,
                                        'fee_currency'                         => $item['feeCurrency'] ?? null,
                                        'redeem_value'                         => $item['redeemValue'] ?? null,
                                        'is_variable_product'                  => $item['isVariableProduct'] ?? false,
                                        'vat_category'                         => $item['vatCategory'] ?? null,
                                        'in_scope'                             => $item['inScope'] ?? true,

                                        'is_g2g'                               => 0,
                                        'api_response'                         => $item,
                                        'sync_seen'                            => 1,
                                        'deleted_at'                           => null,
                                    ];

                                    $existingProduct = Product::withTrashed()->where('slug', $item['slug'])->first();
                                    $isNew = !$existingProduct;

                                    try {
                                        $product = Product::withTrashed()->updateOrCreate(
                                            ['slug' => $item['slug']],
                                            $productData
                                        );
                                    } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                                        $fallbackProduct = Product::withTrashed()->where('name', $item['name'])->first();
                                        
                                        if ($fallbackProduct) {
                                            $fallbackProduct->update($productData);
                                            $product = $fallbackProduct;
                                            $isNew = false;
                                        } else {
                                            throw $e; 
                                        }
                                    }

                                    if ($isNew) {
                                        $totalImported++;
                                        $createdProducts[] = $item; 
                                    } else {
                                        $totalUpdated++;
                                        $updatedProducts[] = $item; 
                                    }

                                } catch (Throwable $e) {
                                    report($e);
                                    $totalFailed++;
                                    $failedProducts[] = [
                                        'slug'  => $item['slug'] ?? null,
                                        'name'  => $item['name'] ?? null,
                                        'raw'   => $item,
                                        'error' => $e->getMessage(),
                                    ];
                                }
                            }

                            $offset += $limit;
                        } while (count($products) === $limit);

                    } catch (Throwable $e) {
                        report($e);
                        $totalFailed++;
                        $failedProducts[] = ['brand' => $brand->slug, 'error' => $e->getMessage()];
                    }
                }
            });

            $syncLog->refresh();
            if ($syncLog->status !== 'stopped') {
                Product::query()->where('sync_seen', 0)->whereNull('deleted_at')->delete();

                $syncLog->update([
                    'status'        => $totalFailed > 0 ? 'failed' : 'success',
                    'total_count'   => $totalImported + $totalUpdated + $totalSkipped,
                    'created_count' => $totalImported,
                    'updated_count' => $totalUpdated,
                    'skipped_count' => $totalSkipped,
                    'failed_count'  => $totalFailed,
                    'completed_at'  => now(),
                    'message'       => 'Relograde products import completed successfully',
                    'payload'       => [
                        'created_products' => $createdProducts, 
                        'updated_products' => $updatedProducts,
                        'skipped_products' => $skippedProducts,
                        'failed_products'  => $failedProducts,
                    ]
                ]);

                event(new ProductSyncEvent('success', 'Product import completed successfully!'));
            }

        } catch (Throwable $e) {
            report($e);
            $syncLog->refresh();
            if ($syncLog->status !== 'stopped') {
                $syncLog->update([
                    'status'       => 'failed',
                    'completed_at' => now(),
                    'message'      => $e->getMessage()
                ]);
                event(new ProductSyncEvent('failed', 'Critical error: ' . $e->getMessage()));
            }
        }
    }
}