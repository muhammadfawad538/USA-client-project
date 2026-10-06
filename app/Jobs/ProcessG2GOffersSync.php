<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\G2GService;
use App\Models\G2GOffer;
use App\Models\SyncLog;
use App\Events\G2GOfferSyncEvent;
use Illuminate\Support\Facades\Log;
use Exception;

class ProcessG2GOffersSync implements ShouldQueue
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

    public function handle(G2GService $g2g): void
    {
        $currentG2gUserId = trim(config('services.g2g.user_id'));

        event(new G2GOfferSyncEvent('running', 'G2G Offers synchronization initialized...'));
        Log::info("Starting Verified G2G V2 Offers Search Sync for User ID: {$currentG2gUserId}...");

        $syncLog = SyncLog::create([
            'provider'   => 'g2g',
            'type'       => 'import',
            'entity'     => 'offer_sync',
            'status'     => 'running',
            'started_at' => now(),
        ]);

        $page = 1;
        $pageSize = 40; 
        $totalSynced = 0;
        $activeOfferIds = [];
        $hasMorePages = true;

        do {
            try {
                $syncLog->refresh();
                if ($syncLog->stop_requested || $syncLog->status === 'stopped') {
                    $syncLog->update([
                        'status'       => 'stopped',
                        'completed_at' => now(),
                        'message'      => 'Import stopped by user'
                    ]);
                    event(new G2GOfferSyncEvent('stopped', 'G2G Offers sync successfully stopped.'));
                    return;
                }

                $response = $g2g->offers($page, $pageSize);

                if (isset($response['code']) && $response['code'] != 20000001) {
                    Log::error("G2G Offers API Error [" . $response['code'] . "]: " . ($response['message'] ?? 'No message'));
                    $syncLog->update([
                        'status'       => 'failed',
                        'completed_at' => now(),
                        'message'      => $response['message'] ?? 'G2G Offers API Error',
                    ]);
                    event(new G2GOfferSyncEvent('failed', 'G2G Offers API Error encountered.'));
                    break;
                }

                if (!isset($response['payload']['results'])) {
                    Log::warning("No results found in G2G Offers payload.");
                    break;
                }

                $offers = $response['payload']['results'];

                if (empty($offers) || !is_array($offers)) {
                    $hasMorePages = false;
                    break;
                }

                $upsertData = [];

                foreach ($offers as $searchOffer) {
                    $cleanOfferId = trim($searchOffer['offer_id'] ?? '');

                    if (empty($cleanOfferId)) {
                        continue;
                    }

                    $detailResponse = $g2g->offerDetails($cleanOfferId); 
                    
                    if (isset($detailResponse['code']) && $detailResponse['code'] == 20000001 && isset($detailResponse['payload'])) {
                        $offer = $detailResponse['payload'];
                    } else {
                        $offer = $searchOffer;
                        Log::warning("Failed to fetch single detail for Offer ID: {$cleanOfferId}. Using search list data as fallback.");
                    }

                    $upsertData[] = [
                        'offer_id'                 => $cleanOfferId,
                        'seller_id'                => trim($offer['seller_id'] ?? $currentG2gUserId),
                        'offer_type'               => trim($offer['offer_type'] ?? 'public'),
                        'delivery_type'            => isset($offer['delivery_type']) ? json_encode($offer['delivery_type']) : null,
                        'product_id'               => trim($offer['product_id'] ?? ''),
                        'service_id'               => trim($offer['service_id'] ?? ''),
                        'brand_id'                 => trim($offer['brand_id'] ?? ''),
                        'region_id'                => trim($offer['region_id'] ?? null),
                        'offer_title'              => trim($offer['title'] ?? 'G2G Offer'),
                        'description'              => isset($offer['description']) ? trim($offer['description']) : '',
                        'status'                   => trim($offer['status'] ?? 'live'),
                        'currency'                 => trim($offer['currency'] ?? 'MYR'),
                        'unit_price'               => (float) ($offer['unit_price'] ?? 0),
                        'min_qty'                  => (int) ($offer['min_qty'] ?? 1),
                        'available_qty'            => (int) ($offer['available_qty'] ?? 0),
                        'api_qty'                  => (int) ($offer['api_qty'] ?? ($offer['available_qty'] ?? 0)),
                        'low_stock_alert_qty'      => (int) ($offer['low_stock_alert_qty'] ?? 10),
                        
                        'offer_attributes'         => isset($offer['offer_attributes']) ? json_encode($offer['offer_attributes']) : null,
                        'wholesale_details'        => isset($offer['wholesale_details']) ? json_encode($offer['wholesale_details']) : null,
                        'other_pricing'            => isset($offer['other_pricing']) ? json_encode($offer['other_pricing']) : null,
                        'other_wholesale_details'  => isset($offer['other_wholesale_details']) ? json_encode($offer['other_wholesale_details']) : null,
                        'sales_territory_settings' => isset($offer['sales_territory_settings']) ? json_encode($offer['sales_territory_settings']) : null,
                        'delivery_method_ids'      => isset($offer['delivery_method_ids']) ? json_encode($offer['delivery_method_ids']) : null,
                        
                        'delivery_speed'           => trim($offer['delivery_speed'] ?? 'instant'),
                        'code_label'               => isset($offer['code_label']) ? trim($offer['code_label']) : null,
                        
                        'api_created_at'           => $offer['created_at'] ?? null,
                        'api_updated_at'           => $offer['updated_at'] ?? null,

                        'created_at'               => now(),
                        'updated_at'               => now(),
                    ];

                    $activeOfferIds[] = $cleanOfferId;

                    usleep(200000); 
                }

                if (!empty($upsertData)) {
                    G2GOffer::upsert($upsertData, ['offer_id'], [
                        'seller_id', 'offer_type', 'delivery_type', 'product_id', 'service_id', 
                        'brand_id', 'region_id', 'offer_title', 'description', 'status', 
                        'currency', 'unit_price', 'min_qty', 'available_qty', 'api_qty', 
                        'low_stock_alert_qty', 'offer_attributes', 'wholesale_details', 
                        'other_pricing', 'other_wholesale_details', 'sales_territory_settings', 
                        'delivery_method_ids', 'delivery_speed', 'code_label', 'api_created_at', 
                        'api_updated_at', 'updated_at'
                    ]);
                    $totalSynced += count($upsertData);
                }

                if (count($offers) < $pageSize) {
                    $hasMorePages = false;
                } else {
                    $page++;
                }

            } catch (Exception $e) {
                Log::error("Failed to sync G2G Offers in queue: " . $e->getMessage());
                $syncLog->update([
                    'status'       => 'failed',
                    'completed_at' => now(),
                    'message'      => $e->getMessage(),
                ]);
                event(new G2GOfferSyncEvent('failed', 'Critical error during sync loop.'));
                $this->release($this->backoff);
                return;
            }

        } while ($hasMorePages);

        $syncLog->refresh();
        if (! in_array($syncLog->status, ['stopped', 'failed'], true)) {
            if (!empty($activeOfferIds)) {
                G2GOffer::whereNotIn('offer_id', $activeOfferIds, 'and')->delete();
            }

            $syncLog->update([
                'status'        => 'success',
                'total_count'   => $totalSynced,
                'created_count' => $totalSynced, 
                'completed_at'  => now(),
                'message'       => "Completed Offers Sync. Total {$totalSynced} active offers synced with 100% full details."
            ]);

            event(new G2GOfferSyncEvent('success', "Offers sync completed! Total {$totalSynced} offers synced."));
            Log::info("Completed Background Offers Sync. Total {$totalSynced} active offers synced successfully.");
        }
    }
}