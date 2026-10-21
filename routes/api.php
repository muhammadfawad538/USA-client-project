<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\G2A\MerchantApiController;
use App\Http\Controllers\G2A\MerchantOAuthController;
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

// Freshdesk agent-reply postback, registered as a Freshdesk automation rule (see
// setup instructions). Mirrors an agent's reply onto the matching local ticket.
Route::post('/webhooks/freshdesk', [FreshdeskWebhookController::class, 'handle']);

// G2A's own Token URL -- the OAuth2 client-credentials exchange their
// Merchant API setup screen asks for. Deliberately outside the
// g2a.merchant group below: this is how a caller obtains the token that
// group then checks, so it cannot itself require one.
Route::post('/g2a/oauth/token', [MerchantOAuthController::class, 'issueToken']);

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