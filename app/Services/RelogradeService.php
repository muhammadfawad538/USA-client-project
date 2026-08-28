<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Response;
use App\Models\Settings;
use App\Services\LiveApiGuard;

class RelogradeService
{
    protected string $baseUrl;
    protected ?string $apiKey;

    public function __construct()
    {
        $this->baseUrl = rtrim(Settings::getSystemSetting('relograde_api_url', 'https://connect.relograde.com/api/1.02'), '/');
        $this->apiKey  = Settings::getSystemSetting('relograde_api_key');
    }

    protected function getSecureHeaders(): array
    {
        $cleanKey = $this->apiKey ? trim($this->apiKey) : '';
        $authorizationHeader = str_starts_with($cleanKey, 'Bearer ') ? $cleanKey : 'Bearer ' . $cleanKey;

        return [
            'Authorization' => $authorizationHeader,
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
        ];
    }
    
    public function getBrand(string $slug): array
    {
        $response = Http::timeout(60)
            ->retry(3, 1000)
            ->withHeaders($this->getSecureHeaders())
            ->get($this->baseUrl . '/brand', [
                'slug' => $slug
            ]);

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body(),
        ];
    }

    public function getBrands(): array
    {
        $response = Http::timeout(60)
            ->retry(3, 1000)
            ->withHeaders($this->getSecureHeaders())
            ->get($this->baseUrl . '/brand');

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body(),
        ];
    }

    public function getProducts(string $brandSlug, int $limit = 100, int $offset = 0): array
    {
        $response = Http::timeout(120)
            ->retry(3, 1000)
            ->withHeaders($this->getSecureHeaders())
            ->get($this->baseUrl . '/product', [
                'brandSlug' => $brandSlug,
                'limit'     => $limit,
                'offset'    => $offset,
            ]);

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body(),
        ];
    }

    public function getOrders(): array
    {
        $response = Http::timeout(120)
            ->retry(3, 1000)
            ->withHeaders($this->getSecureHeaders())
            ->get($this->baseUrl . '/order');

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body(),
        ];
    }

    public function getOrder(string $trx): array
    {
        $response = Http::timeout(120)
            ->retry(3, 1000)
            ->withHeaders($this->getSecureHeaders())
            ->get($this->baseUrl . '/order/' . $trx);

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body(),
        ];
    }

    /**
     * Confirming an order finalises money that has already been committed, so it
     * sits behind the same guard as a purchase. Not something a development
     * environment should be able to do.
     */
    public function confirmOrder(string $trx): array
    {
        LiveApiGuard::assertSupplierOrdersAllowed('Relograde (confirm order)');

        $response = Http::timeout(120)
            ->retry(3, 1000)
            ->withHeaders($this->getSecureHeaders())
            ->patch($this->baseUrl . '/order/confirm/' . $trx);

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body(),
        ];
    }

    /** Alters the state of a real order at the supplier. Guarded. */
    public function resolveOrder(string $trx): array
    {
        LiveApiGuard::assertSupplierOrdersAllowed('Relograde (resolve order)');

        $response = Http::timeout(120)
            ->retry(3, 1000)
            ->withHeaders($this->getSecureHeaders())
            ->patch($this->baseUrl . '/order/resolve/' . $trx);

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body(),
        ];
    }

    /** Alters the state of a real order at the supplier. Guarded. */
    public function cancelOrder(string $trx): array
    {
        LiveApiGuard::assertSupplierOrdersAllowed('Relograde (cancel order)');

        $response = Http::timeout(120)
            ->retry(3, 1000)
            ->withHeaders($this->getSecureHeaders())
            ->patch($this->baseUrl . '/order/cancel/' . $trx);

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body(),
        ];
    }
    
    /**
     * Place a real, money-spending order.
     *
     * Deliberately not wrapped in retry(). Every other call here is a safe read, but
     * this one is not idempotent: a request that reaches Relograde and then times out
     * on the way back looks identical to one that never arrived, and retrying it buys
     * the product a second time. A timeout is raised to the caller to reconcile
     * instead — see G2GWebhookController::processRelogradeOrder().
     */
    public function createOrder(array $payload): array
    {
        LiveApiGuard::assertSupplierOrdersAllowed('Relograde');

        $response = Http::timeout(120)
            ->withHeaders($this->getSecureHeaders())
            ->post($this->baseUrl . '/order', $payload);

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body()
        ];
    }

    public function getAccountBalances(): array
    {
        $response = Http::timeout(60)
            ->retry(3, 1000)
            ->withHeaders($this->getSecureHeaders())
            ->get($this->baseUrl . '/account');

        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'data'    => $response->json(),
            'body'    => $response->body(),
        ];
    }
}