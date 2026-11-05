<?php

namespace App\Jobs;

use App\Events\G2GOfferSyncStatus;
use App\Models\G2GOffer;
use App\Models\SyncLog;
use App\Models\G2GProductMapping;
use App\Services\Exceptions\G2GOfferNotFoundException;
use App\Services\G2GService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class DeleteG2GOfferJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected int $offerId;

    protected ?string $g2gOfferId;

    public function __construct(int $offerId, ?string $g2gOfferId)
    {
        $this->offerId = $offerId;
        $this->g2gOfferId = $g2gOfferId;
    }

    public function handle(G2GService $g2gService): void
    {
        $syncLog = SyncLog::create([
            'provider' => 'g2g',
            'type' => 'delete',
            'entity' => 'g2g_offer',
            'status' => 'running',
            'started_at' => Carbon::now(),
        ]);

        try {
            event(new G2GOfferSyncStatus([
                'status' => 'running',
                'message' => 'Verifying and removing listing from live store...',
            ]));

            $offer = G2GOffer::find($this->offerId);

            if (empty($this->g2gOfferId)) {
                throw new \Exception('Live Product ID (offer_id) is missing or blank for Local ID: '.$this->offerId);
            }

            $g2gService->deleteOffer($this->g2gOfferId);

            if ($offer) {
                $offer->delete();
            }

            \Log::info('Attempting to delete Mapping with G2G Offer ID: ' . $this->g2gOfferId);

            $deletedRows = G2GProductMapping::where('g2g_offer_id', $this->g2gOfferId)->delete();

            \Log::info('Number of rows deleted: ' . $deletedRows);

            $syncLog->update([
                'status' => 'success',
                'completed_at' => Carbon::now(),
            ]);

            event(new G2GOfferSyncStatus([
                'status' => 'success',
                'message' => 'Offer has been successfully removed from the store.',
            ]));

        } catch (G2GOfferNotFoundException $e) {
            // Offer already gone on G2G side - treat as success and clean up locally
            \Log::info('G2G offer already deleted, cleaning up local row', [
                'g2g_offer_id' => $this->g2gOfferId,
                'local_offer_id' => $this->offerId,
            ]);

            if ($offer) {
                $offer->delete();
            }

            \Log::info('Attempting to delete Mapping with G2G Offer ID: ' . $this->g2gOfferId);

            $deletedRows = G2GProductMapping::where('g2g_offer_id', $this->g2gOfferId)->delete();

            \Log::info('Number of rows deleted: ' . $deletedRows);

            $syncLog->update([
                'status' => 'success',
                'completed_at' => Carbon::now(),
            ]);

            event(new G2GOfferSyncStatus([
                'status' => 'success',
                'message' => 'Offer was already removed from G2G; local row cleaned up.',
            ]));

        } catch (\Throwable $e) {
            $syncLog->update([
                'status' => 'failed',
                'completed_at' => Carbon::now(),
            ]);

            event(new G2GOfferSyncStatus([
                'status' => 'failed',
                'message' => 'Deletion Failed: '.$e->getMessage(),
            ]));

            throw $e;
        }
    }
}