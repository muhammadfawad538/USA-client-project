<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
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