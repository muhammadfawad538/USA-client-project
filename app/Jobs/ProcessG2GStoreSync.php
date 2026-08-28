<?php

namespace App\Jobs;

use App\Models\G2GStore;
use App\Services\G2GService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessG2GStoreSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = 10;

    public function handle(G2GService $g2g): void
    {
        $currentG2gUserId = trim(config('services.g2g.user_id'));

        try {
            $response = $g2g->storeProfile();

            if (isset($response['code']) && $response['code'] != 20000001) {
                return;
            }

            if (! isset($response['payload'])) {
                return;
            }

            $storeData = $response['payload'];
            $apiUserId = trim($storeData['user_id'] ?? $currentG2gUserId);
            $currency = isset($storeData['selling_currencies'][0]) ? $storeData['selling_currencies'][0] : 'USD';

            G2GStore::updateOrCreate(
                ['store_id' => $apiUserId],
                [
                    'store_name' => 'G2G Merchant '.$apiUserId,
                    'member_since' => 'Account: '.trim($storeData['account_status'] ?? 'active'),
                    'successful_delivery' => 'Seller: '.trim($storeData['seller_status'] ?? 'active'),
                    'followers' => 0,
                    'following' => 0,
                ]
            );
        } catch (Exception $e) {
            $this->release($this->backoff);
        }
    }
}
