<?php

namespace App\Jobs;

use App\Events\G2GOfferSyncEvent;
use App\Models\MarketplaceOrder;
use App\Models\Invoice;
use App\Services\Marketplaces\MarketplaceCurrency;
use App\Models\SyncLog;
use App\Services\G2GService;
use App\Services\Invoicing\InvoiceRecorder;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessG2GOrdersSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $backoff = 20;

    public function __construct()
    {
        // Bulk catalogue metadata, kept off the priority queue so it never makes
        // a manual single-product push (g2g-priority) wait behind it.
        $this->onQueue('g2g-bulk');
    }

    public function handle(G2GService $g2g): void
    {
        event(new G2GOfferSyncEvent('running', 'G2G Full Orders database synchronization initiated...'));

        $syncLog = SyncLog::create([
            'provider' => 'g2g',
            'type' => 'import',
            'entity' => 'order_sync',
            'status' => 'running',
            'started_at' => now(),
        ]);

        $targetStatuses = ['delivering', 'completed'];
        $totalSynced = 0;

        foreach ($targetStatuses as $status) {
            $page = 1;
            $pageSize = 40;
            $hasMorePages = true;

            Log::info("Processing G2G Orders Pipeline for status state: {$status}");

            do {
                try {
                    $syncLog->refresh();
                    if ($syncLog->stop_requested || $syncLog->status === 'stopped') {
                        $syncLog->update([
                            'status' => 'stopped',
                            'completed_at' => now(),
                            'message' => 'Orders import forcefully stopped by administrator.',
                        ]);
                        event(new G2GOfferSyncEvent('stopped', 'G2G Orders sync stopped.'));

                        return;
                    }

                    $response = $g2g->orders($page, $pageSize, $status);

                    if (isset($response['code']) && $response['code'] != 20000001) {
                        break;
                    }

                    $payloadData = $response['payload'] ?? [];
                    $ordersList = [];

                    if (isset($payloadData['order_id'])) {
                        $ordersList[] = $payloadData;
                        $hasMorePages = false;
                    } elseif (isset($payloadData['results']) && is_array($payloadData['results'])) {
                        $ordersList = $payloadData['results'];
                    } elseif (is_array($payloadData) && ! empty($payloadData)) {
                        $ordersList = $payloadData;
                    }

                    if (empty($ordersList)) {
                        $hasMorePages = false;
                        break;
                    }

                    $upsertData = [];
                    foreach ($ordersList as $order) {
                        $cleanOrderId = trim($order['order_id'] ?? '');
                        if (empty($cleanOrderId)) {
                            continue;
                        }

                        // The currency the buyer actually paid in, or nothing.
                        //
                        // This used to fall back to 'MYR', which is the same defect
                        // the client reported on the webhook path: an order settled
                        // in AUD came back through this sync labelled as something
                        // else, and the invoices built from order history inherited
                        // the error. An unstated currency is recorded as unknown.
                        $currency = MarketplaceCurrency::resolve($order);

                        $upsertData[] = [
                            'marketplace' => MarketplaceOrder::MARKETPLACE_G2G,
                            'order_id' => $cleanOrderId,
                            'seller_store_name' => $order['seller_store_name'] ?? null,
                            'seller_id' => $order['seller_id'] ?? null,
                            'buyer_id' => $order['buyer_id'] ?? null,
                            'order_status' => $order['order_status'] ?? $status,
                            'amount' => (float) ($order['amount'] ?? 0),
                            'unit_price' => (float) ($order['unit_price'] ?? 0),
                            'currency' => $currency,
                            'checkout_currency' => $order['checkout_currency'] ?? null,
                            'offer_currency' => $order['offer_currency'] ?? null,
                            'currency_unresolved' => $currency === null,
                            'purchased_qty' => (int) ($order['purchased_qty'] ?? 0),
                            'delivered_qty' => (int) ($order['delivered_qty'] ?? 0),
                            'refunded_qty' => (int) ($order['refunded_qty'] ?? 0),
                            'defected_qty' => (int) ($order['defected_qty'] ?? 0),
                            'replacement_qty' => (int) ($order['replacement_qty'] ?? 0),
                            'api_created_at' => $order['created_at'] ?? null,
                            'api_updated_at' => $order['updated_at'] ?? null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }

                    if (! empty($upsertData)) {
                        // Matched on the marketplace as well as the reference: an
                        // order id is unique within a marketplace, not across them.
                        MarketplaceOrder::upsert($upsertData, ['marketplace', 'order_id'], [
                            'seller_store_name', 'seller_id', 'buyer_id', 'order_status',
                            'amount', 'unit_price', 'currency', 'checkout_currency',
                            'offer_currency', 'currency_unresolved', 'purchased_qty',
                            'delivered_qty', 'refunded_qty', 'defected_qty', 'replacement_qty',
                            'api_created_at', 'api_updated_at', 'updated_at',
                        ]);
                        $totalSynced += count($upsertData);

                        // Item 2: Flag Consumer Sale invoices for cancelled/refunded orders from this batch
                        $recorder = app(InvoiceRecorder::class);
                        foreach ($upsertData as $orderData) {
                            $orderStatus = strtolower($orderData['order_status'] ?? '');
                            if (! in_array($orderStatus, ['cancelled', 'refunded'], true)) {
                                continue;
                            }
                            $orderId = $orderData['order_id'] ?? null;
                            if ($orderId === null) {
                                continue;
                            }
                            try {
                                $recorder->flagNeedsReview(
                                    MarketplaceOrder::MARKETPLACE_G2G,
                                    $orderId,
                                    $orderStatus
                                );
                            } catch (\Throwable $e) {
                                Log::warning('[CONSUMER SALE FLAG] Failed to flag invoice for review during order sync.', [
                                    'order_id' => $orderId,
                                    'error'    => $e->getMessage(),
                                ]);
                            }
                        }
                    }

                    if (count($ordersList) < $pageSize) {
                        $hasMorePages = false;
                    } else {
                        $page++;
                    }

                    usleep(250000);

                } catch (Exception $e) {
                    Log::error("Error processing page loop inside order status execution [{$status}]: ".$e->getMessage());
                    $hasMorePages = false;
                }
            } while ($hasMorePages);
        }

        $syncLog->refresh();
        if ($syncLog->status !== 'stopped' && $syncLog->status !== 'failed') {
            $syncLog->update([
                'status' => 'success',
                'completed_at' => now(),
                'message' => "Completed full store orders fetch operation. System synchronized {$totalSynced} active matrix orders.",
            ]);

            event(new G2GOfferSyncEvent('success', "All system orders synced! Total {$totalSynced} logs compiled."));
        }
    }
}
