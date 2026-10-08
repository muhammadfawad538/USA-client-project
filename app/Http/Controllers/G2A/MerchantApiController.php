<?php

namespace App\Http\Controllers\G2A;

use App\Http\Controllers\Controller;
use App\Services\Fulfilment\G2AReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * G2A's confirmed Merchant API contract -- G2A calls these five routes on
 * DigVault, not the other way around (see G2AReservationService's own
 * docblock for the confirmed source and the earlier, corrected mistake).
 *
 * Deliberately thin: every real decision (mapping, stock, purchasing,
 * claims, retries) lives in G2AReservationService, which reuses the
 * existing OrderFulfilment/FulfilmentRecovery core unchanged. This class
 * only translates the service's own {status: ...} result into the HTTP
 * status and body this contract expects.
 */
class MerchantApiController extends Controller
{
    public function __construct(private readonly G2AReservationService $reservations) {}

    /** POST /reservation */
    public function reserve(Request $request): JsonResponse
    {
        $items = $request->json()->all();

        if (! is_array($items) || ! array_is_list($items)) {
            return response()->json(['message' => 'Expected a JSON array of {product_id, quantity, additional_data}.'], 400);
        }

        $result = $this->reservations->reserve($items);

        return match ($result['status']) {
            'ok' => response()->json([
                'reservation_id' => $result['reservation_id'],
                'stock'          => $result['stock'],
            ], 200),
            'out_of_stock', 'invalid' => response()->json(['message' => $result['error']], 400),
        };
    }

    /** PUT /reservation/{reservation_id} */
    public function renew(string $reservationId): JsonResponse
    {
        $result = $this->reservations->renew($reservationId);

        return match ($result['status']) {
            'ok'       => response()->json(['reservation_id' => $result['reservation_id'], 'expires_at' => $result['expires_at']], 200),
            'not_found' => response()->json(['message' => 'Reservation not found.'], 404),
            'conflict'  => response()->json(['message' => $result['error']], 409),
        };
    }

    /** DELETE /reservation/{reservation_id} */
    public function release(string $reservationId): JsonResponse
    {
        $result = $this->reservations->release($reservationId);

        return match ($result['status']) {
            'ok'        => response()->json([], 200),
            'not_found' => response()->json(['message' => 'Reservation not found.'], 404),
            'conflict'  => response()->json(['message' => $result['error']], 409),
        };
    }

    /** POST /order */
    public function order(Request $request): JsonResponse
    {
        $reservationId = trim((string) $request->input('reservation_id', ''));
        $g2aOrderId    = trim((string) $request->input('g2a_order_id', ''));

        if ($reservationId === '' || $g2aOrderId === '') {
            return response()->json(['message' => 'reservation_id and g2a_order_id are both required.'], 400);
        }

        $result = $this->reservations->confirmOrder($reservationId, $g2aOrderId);

        return match ($result['status']) {
            'ready'     => response()->json(['stock' => $result['stock']], 200),
            'pending'   => response()->json([], 202),
            'not_found' => response()->json(['message' => 'Reservation not found.'], 404),
            'expired'   => response()->json(['message' => 'Reservation has expired.'], 410),
            'conflict'  => response()->json(['message' => $result['error']], 409),
        };
    }

    /** GET /order/{order_id}/inventory */
    public function inventory(string $orderId): JsonResponse
    {
        $result = $this->reservations->inventory($orderId);

        return match ($result['status']) {
            'ready'     => response()->json(['stock' => $result['stock']], 200),
            'pending'   => response()->json([], 202),
            'not_found' => response()->json(['message' => 'Order not found.'], 404),
        };
    }
}
