<?php

namespace App\Jobs;

use App\Events\RelogradeOrderSyncEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderLine;
use App\Models\SyncLog;
use App\Services\RelogradeService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class ProcessRelogradeOrdersSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $backoff = 20;

    public function handle(RelogradeService $relograde): void
    {
        event(new RelogradeOrderSyncEvent('running', 'Relograde full orders synchronization initiated...'));

        $syncLog = SyncLog::create([
            'provider' => 'relograde',
            'type' => 'import',
            'entity' => 'order_sync',
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $response = $relograde->getOrders(); 
            
            $ordersList = [];
            if (isset($response['data']['data']) && is_array($response['data']['data'])) {
                $ordersList = $response['data']['data'];
            } elseif (isset($response['data']) && is_array($response['data'])) {
                $ordersList = $response['data'];
            } elseif (is_array($response)) {
                $ordersList = $response;
            }

            if (empty($ordersList)) {
                $syncLog->update([
                    'status' => 'success',
                    'completed_at' => now(),
                    'message' => 'No remote container orders found after deep parsing.',
                ]);
                event(new RelogradeOrderSyncEvent('success', 'Sync finished. Storage was already up to date.'));
                return;
            }

            $totalSynced = 0;

            foreach ($ordersList as $orderData) {
                if (is_object($orderData)) {
                    $orderData = (array) $orderData;
                }

                $trx = $orderData['trx'] ?? null;
                if (empty($trx)) {
                    continue;
                }

                $syncLog->refresh();
                if ($syncLog->stop_requested || $syncLog->status === 'stopped') {
                    event(new RelogradeOrderSyncEvent('stopped', 'Sync operation forcefully aborted by admin.'));
                    return;
                }

                DB::transaction(function () use ($orderData, $trx, &$totalSynced) {
                    $providerCreatedAt = isset($orderData['dateCreated']) ? date('Y-m-d H:i:s', strtotime($orderData['dateCreated'])) : now();

                    $localOrder = Order::updateOrCreate(
                        ['trx' => $trx],
                        [
                            'reference' => $orderData['reference'] ?? null,
                            'type' => $orderData['type'] ?? 'api',
                            'state' => $orderData['state'] ?? 'sandbox',
                            'payment_status' => $orderData['paymentStatus'] ?? 'paid',
                            'order_status' => $orderData['orderStatus'] ?? 'created',
                            'is_balance_payment' => $orderData['isBalancePayment'] ?? true,
                            'downloaded' => $orderData['downloaded'] ?? false,
                            'price_currency' => $orderData['priceCurrency'] ?? 'eur',
                            'price_amount' => $orderData['priceAmount'] ?? 0,
                            'price_vat' => $orderData['priceVat'] ?? 0,
                            'price_incl_vat' => $orderData['priceInclVat'] ?? 0,
                            'price_fx' => $orderData['priceFx'] ?? 1.0,
                            'provider_created_at' => $providerCreatedAt,
                            'provider_response' => $orderData,
                        ]
                    );

                    if (!empty($orderData['items'])) {
                        foreach ($orderData['items'] as $itemData) {
                            if (is_object($itemData)) $itemData = (array) $itemData;
                            $product = $itemData['product'] ?? [];
                            if (is_object($product)) $product = (array) $product;

                            $orderItem = OrderItem::updateOrCreate(
                                [
                                    'order_id' => $localOrder->id,
                                    'product_slug' => $itemData['productSlug'] ?? ''
                                ],
                                [
                                    'product_id' => $product['id'] ?? null,
                                    'product_name' => $product['name'] ?? '',
                                    'brand' => $product['brand'] ?? '',
                                    'product_type' => $product['productType'] ?? '',
                                    'region' => $product['region'] ?? '',
                                    'redeem_type' => $product['redeemType'] ?? '',
                                    'amount' => $itemData['amount'] ?? 0,
                                    'price_currency' => $itemData['priceCurrency'] ?? 'eur',
                                    'single_price_amount' => $itemData['singlePriceAmount'] ?? 0,
                                    'total_price_amount' => $itemData['totalPriceAmount'] ?? 0,
                                    'total_price_vat' => $itemData['totalPriceVat'] ?? 0,
                                    'total_price_incl_vat' => $itemData['totalPriceInclVat'] ?? 0,
                                    'face_value_amount' => $itemData['faceValueAmount'] ?? 0,
                                    'face_value_currency' => $itemData['faceValueCurrency'] ?? 'eur',
                                    'lines_completed' => $itemData['linesCompleted'] ?? 0,
                                    'provider_response' => $itemData,
                                ]
                            );

                            if (!empty($itemData['orderLines'])) {
                                foreach ($itemData['orderLines'] as $line) {
                                    if (is_object($line)) $line = (array) $line;
                                    
                                    if (isset($line['tag']) && str_contains($line['tag'], 'aborting normalization')) {
                                        continue; 
                                    }

                                    $voucherExpiry = isset($line['voucherDateExpired']) ? date('Y-m-d H:i:s', strtotime($line['voucherDateExpired'])) : null;

                                    OrderLine::updateOrCreate(
                                        [
                                            'order_item_id' => $orderItem->id,
                                            'tag' => $line['tag'] ?? ''
                                        ],
                                        [
                                            'status' => $line['status'] ?? '',
                                            'voucher_code' => $line['voucherCode'] ?? null,
                                            'voucher_serial' => $line['voucherSerial'] ?? null,
                                            'token' => $line['token'] ?? null,
                                            'voucher_expiry' => $voucherExpiry,
                                            'provider_response' => $line
                                        ]
                                    );
                                }
                            }
                        }
                    }
                    $totalSynced++;
                });
            }

            $syncLog->update([
                'status' => 'success',
                'completed_at' => now(),
                'message' => "Completed full database fetch operation. Synced {$totalSynced} active matrix orders.",
            ]);

            event(new RelogradeOrderSyncEvent('success', "All Relograde orders synced! Total {$totalSynced} logs compiled."));

        } catch (Exception $e) {
            Log::error("Error processing inside Relograde order sync job: " . $e->getMessage());
            $syncLog->update(['status' => 'failed', 'completed_at' => now(), 'message' => $e->getMessage()]);
            event(new RelogradeOrderSyncEvent('failed', 'Relograde sync operation failed due to exception error.'));
        }
    }
}