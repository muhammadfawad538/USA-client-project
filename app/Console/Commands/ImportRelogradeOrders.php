<?php

namespace App\Console\Commands;

use Throwable;
use App\Models\Order;
use App\Models\Product;
use App\Models\OrderItem;
use App\Models\OrderLine;
use App\Models\OrderSyncLog;
use App\Models\OrderStatusHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Services\RelogradeService;

class ImportRelogradeOrders extends Command
{
    protected $signature = 'relograde:import-orders';
    protected $description = 'Import Orders From Relograde';

    public function handle(RelogradeService $service): int
    {
        $created = 0;
        $updated = 0;
        $failed = 0;

        $syncLog = OrderSyncLog::create([
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {

            Order::query()->update(['sync_seen' => 0]);

            $response = $service->getOrders();
            
            if (!$response['success']) {
                $syncLog->update([
                    'status' => 'failed',
                    'message' => 'Unable to fetch orders',
                    'completed_at' => now(),
                ]);

                return self::FAILURE;
            }

            $orders = $response['data']['data'] ?? [];

            foreach ($orders as $row) {

                DB::beginTransaction();

                try {

                    $existingOrder = Order::withTrashed()
                        ->where('trx', $row['trx'])
                        ->first();

                    $oldStatus = $existingOrder?->order_status;
                    $isNew = !$existingOrder;

                    $order = Order::withTrashed()->updateOrCreate(
                        ['trx' => $row['trx']],
                        [
                            'reference' => $row['reference'] ?? null,
                            'type' => $row['type'] ?? null,
                            'state' => $row['state'] ?? null,
                            'payment_status' => $row['paymentStatus'] ?? null,
                            'order_status' => $row['orderStatus'] ?? null,
                            'is_balance_payment' => $row['isBalancePayment'] ?? false,
                            'downloaded' => $row['downloaded'] ?? false,
                            'price_currency' => $row['priceCurrency'] ?? null,
                            'price_amount' => $row['priceAmount'] ?? 0,
                            'price_vat' => $row['priceVat'] ?? 0,
                            'price_incl_vat' => $row['priceInclVat'] ?? 0,
                            'price_fx' => $row['priceFx'] ?? 1,
                            'provider_created_at' => $row['dateCreated'] ?? null,
                            'provider_response' => $row,
                            'sync_seen' => 1,
                            'deleted_at' => null,
                        ]
                    );

                    if (
                        $oldStatus &&
                        $oldStatus !== ($row['orderStatus'] ?? null)
                    ) {
                        OrderStatusHistory::create([
                            'order_id' => $order->id,
                            'old_status' => $oldStatus,
                            'new_status' => $row['orderStatus'],
                            'provider_response' => $row,
                        ]);
                    }

                    $itemIds = [];

                    foreach (($row['items'] ?? []) as $item) {

                        $product = Product::where(
                            'slug',
                            $item['productSlug'] ?? null
                        )->first();

                        $orderItem = OrderItem::updateOrCreate(
                            [
                                'order_id' => $order->id,
                                'product_slug' => $item['productSlug'] ?? null,
                            ],
                            [
                                'product_id' => $product?->id,
                                'product_name' => $item['product']['name'] ?? null,
                                'brand' => $item['product']['brand'] ?? null,
                                'product_type' => $item['product']['productType'] ?? null,
                                'region' => $item['product']['region'] ?? null,
                                'redeem_type' => $item['product']['redeemType'] ?? null,
                                'amount' => $item['amount'] ?? 1,
                                'price_currency' => $item['priceCurrency'] ?? null,
                                'single_price_amount' => $item['singlePriceAmount'] ?? 0,
                                'total_price_amount' => $item['totalPriceAmount'] ?? 0,
                                'total_price_vat' => $item['totalPriceVat'] ?? 0,
                                'total_price_incl_vat' => $item['totalPriceInclVat'] ?? 0,
                                'face_value_amount' => $item['faceValueAmount'] ?? null,
                                'face_value_currency' => $item['faceValueCurrency'] ?? null,
                                'lines_completed' => $item['linesCompleted'] ?? 0,
                                'provider_response' => $item,
                            ]
                        );

                        $itemIds[] = $orderItem->id;

                        $lineIds = [];

                        foreach (($item['orderLines'] ?? []) as $line) {

                            $orderLine = OrderLine::updateOrCreate(
                                ['tag' => $line['tag']],
                                [
                                    'order_item_id' => $orderItem->id,
                                    'status' => $line['status'] ?? null,
                                    'voucher_code' => $line['voucherCode'] ?? null,
                                    'voucher_serial' => $line['voucherSerial'] ?? null,
                                    'token' => $line['token'] ?? null,
                                    'voucher_expiry' => $line['voucherDateExpired'] ?? null,
                                    'provider_response' => $line,
                                ]
                            );

                            $lineIds[] = $orderLine->id;
                        }

                        OrderLine::where('order_item_id', $orderItem->id)
                            ->whereNotIn('id', $lineIds, 'and')
                            ->delete();
                    }

                    OrderItem::where('order_id', $order->id)
                        ->whereNotIn('id', $itemIds, 'and')
                        ->delete();

                    if ($isNew) {
                        $created++;
                    } else {
                        $updated++;
                    }

                    DB::commit();

                } catch (Throwable $e) {

                    DB::rollBack();
                    report($e);
                    $failed++;
                    $this->error(
                        'Order Import Failed: ' .
                        ($row['trx'] ?? 'Unknown') .
                        ' => ' .
                        $e->getMessage()
                    );

                    $this->error(
                        $e->getFile() .
                        ':' .
                        $e->getLine()
                    );
                }
            }

            Order::where('sync_seen', 0)
                ->whereNull('deleted_at')
                ->delete();

            $syncLog->update([
                'created_count' => $created,
                'updated_count' => $updated,
                'failed_count' => $failed,
                'status' => 'success',
                'completed_at' => now(),
            ]);

            $this->info('Orders Imported Successfully');

            return self::SUCCESS;

        } catch (Throwable $e) {

            report($e);

            $syncLog->update([
                'status' => 'failed',
                'message' => $e->getMessage(),
                'completed_at' => now(),
            ]);

            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
