<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\G2A\MerchantApiController;
use App\Http\Controllers\Webhook\CodesWholesaleWebhookController;
use App\Http\Controllers\Webhook\FreshdeskWebhookController;
use App\Http\Controllers\Webhook\G2GWebhookController;


Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');


// Signature verification happens inside the controller, which reads the secret from
// the settings table. The old VerifyG2GSignature middleware duplicated that check
// against config/services.php instead and was never enabled; it has been removed so
// there is only one source of truth for the webhook secret.
Route::post('/webhooks/g2g/orders', [G2GWebhookController::class, 'handleWebhook']);

// CodesWholesale risk postback. The plan requires this listener as part of the
// integration: when they flag a product, it stops being sold until reviewed.
// This URL is what gets registered in the CodesWholesale portal.
Route::post('/webhooks/codeswholesale/risk', [CodesWholesaleWebhookController::class, 'handleRiskNotification']);

// Freshdesk agent-reply postback, registered as a Freshdesk automation rule (see
// setup instructions). Mirrors an agent's reply onto the matching local ticket.
Route::post('/webhooks/freshdesk', [FreshdeskWebhookController::class, 'handle']);

// G2A's confirmed Merchant API contract -- G2A calls these, DigVault hosts them.
// See App\Services\Fulfilment\G2AReservationService's own docblock for the
// source and the earlier, corrected, backwards implementation. Guarded by
// g2a.merchant (G2AMerchantAuth) rather than left open, the same posture
// the G2G webhook's own signature check already takes.
Route::middleware('g2a.merchant')->group(function () {
    Route::post('/g2a/reservation', [MerchantApiController::class, 'reserve']);
    Route::put('/g2a/reservation/{reservationId}', [MerchantApiController::class, 'renew']);
    Route::delete('/g2a/reservation/{reservationId}', [MerchantApiController::class, 'release']);
    Route::post('/g2a/order', [MerchantApiController::class, 'order']);
    Route::get('/g2a/order/{orderId}/inventory', [MerchantApiController::class, 'inventory']);
});