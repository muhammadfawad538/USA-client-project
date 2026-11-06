<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use App\Models\Settings;
use App\Services\ApiThrottle;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\Exceptions\G2GOfferNotFoundException;
use App\Services\Exceptions\G2GProductNotFoundException;
use App\Services\LiveApiGuard;

class G2GService
{
    protected string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(Settings::getByKey('g2g_base_url', 'https://open-api.g2g.com'), '/');
        $this->apiKey    = Settings::getByKey('g2g_api_key');
        $this->userId    = Settings::getByKey('g2g_user_id');
        $this->secretKey = Settings::getByKey('g2g_secret_key');
    }

    /**
     * Hold back before G2G's limit is reached.
     *
     * G2G does not publish a figure, so this is deliberately conservative and
     * configurable rather than guessed at once and forgotten. Being throttled by us
     * is recoverable; being rejected by G2G partway through a listing run leaves
     * half the catalogue updated and the other half not.
     *
     * `$priority` marks a call a customer is waiting on. Those may use the whole
     * budget; background work stops short and leaves the remainder for them, so a
     * large listing run cannot starve an incoming order. See ApiThrottle.
     */
    protected function throttle(bool $priority = false): void
    {
        $retryAfter = $this->apiThrottle()->take($priority);

        if ($retryAfter === null) {
            return;
        }

        Log::warning('[G2G THROTTLE] Holding back to stay under the rate limit.', [
            'priority'    => $priority,
            'limit'       => $priority ? $this->apiThrottle()->limit() : $this->apiThrottle()->backgroundCeiling(),
            'retry_after' => $retryAfter,
        ]);

        throw new ApiRateLimitException('g2g', $retryAfter);
    }

    public function apiThrottle(): ApiThrottle
    {
        return new ApiThrottle('g2g', (int) config('services.g2g.requests_per_minute', 60));
    }

    /**
     * A catalogue read that is worth remembering.
     *
     * Only successful responses are cached — caching a failure would turn one bad
     * minute into hours of the same bad answer. The window is short enough that a
     * change on G2G's side corrects itself without anyone intervening.
     */
    private function cachedRead(string $key, callable $fetch, bool $priority = false)
    {
        $cacheKey = self::cachePrefix().$key;
        $cached   = Cache::get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        $this->throttle($priority);

        $response = $fetch();

        if (is_array($response) && ! empty($response['payload'])) {
            Cache::put($cacheKey, $response, now()->addMinutes(
                (int) config('services.g2g.catalogue_cache_minutes', 360)
            ));
        }

        return $response;
    }

    /**
     * Forget the cached catalogue metadata.
     *
     * For when G2G changes a product's attributes and the listing run needs to see
     * it before the window expires.
     */
    public static function flushG2GCache(): void
    {
        // Done by bumping a version that every key carries, rather than deleting
        // keys. Cache tags need Redis or Memcached and this runs on the file driver,
        // so tagging would silently not work; the old entries simply become
        // unreachable and expire on their own.
        Cache::forever('g2g-catalogue-version', self::cacheVersion() + 1);

        Log::info('[G2G] Cached catalogue metadata cleared.');
    }

    private static function cacheVersion(): int
    {
        return (int) Cache::get('g2g-catalogue-version', 1);
    }

    private static function cachePrefix(): string
    {
        return 'g2g-catalogue:v'.self::cacheVersion().':';
    }

    /**
     * $params is accepted for compatibility with every existing call site
     * (only brands() ever passes a non-empty array, for its `after` cursor)
     * but is deliberately never folded into the signature.
     *
     * It used to be: a non-empty $params sorted itself into a query string and
     * signed `$endpoint . '?' . $queryString`, which is exactly why brands()
     * failed with a 40100001 "Signature Mismatched" on every page after the
     * first -- page 1 sends no params and signed correctly by accident, but
     * page 2 onward always carries `after` and signed a string G2G's server
     * never expected. fetchProducts() was never affected because it has
     * always signed the bare endpoint only, regardless of its own query
     * parameters (category_id, brand_id, service_id, after) -- confirmed live
     * against the real API: product pagination with `after` has worked
     * throughout, while brands() pagination never got past page one. This
     * brings brands() in line with that already-correct, already-proven
     * scheme rather than inventing a third one.
     */
    protected function authHeaders(string $endpoint, array $params = []): array
    {
        $timestamp = (string) round(microtime(true) * 1000);

        $apiKey    = Settings::getByKey('g2g_api_key');
        $userId    = Settings::getByKey('g2g_user_id');
        $secretKey = Settings::getByKey('g2g_secret_key');

        $canonicalString = $endpoint . $apiKey . $userId . $timestamp;
        $signature       = hash_hmac('sha256', $canonicalString, $secretKey);

        return [
            'g2g-api-key'   => $apiKey,
            'g2g-userid'    => $userId,
            'g2g-timestamp' => $timestamp,
            'g2g-signature' => $signature,
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json'
        ];
    }

    public function storeProfile()
    {
        // Priority: the order webhook waits on this, so it draws on the reserve a
        // listing run is not allowed to touch. It still counts against the budget,
        // so the total stays honest.
        $this->throttle(priority: true);

        $endpoint = '/v2/store';
        $headers = $this->authHeaders($endpoint);
        $url = $this->baseUrl . $endpoint;

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => array(
                'g2g-api-key: ' . $headers['g2g-api-key'],
                'g2g-userid: ' . $headers['g2g-userid'],
                'g2g-timestamp: ' . $headers['g2g-timestamp'],
                'g2g-signature: ' . $headers['g2g-signature'],
                'Accept: application/json',
                'Content-Type: application/json'
            ),
        ));

        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);

        if ($err) {
            throw new Exception("cURL Error in Store Profile API: " . $err);
        }

        return json_decode($response, true);
    }

    public function offers(int $page = 1, int $pageSize = 20)
    {
        $this->throttle();

        $timestamp = (string) round(microtime(true) * 1000);
        $currentG2gUserId = trim($this->userId);

        $bodyParams = [
            'filter' => [
                'status' => 'live'
            ],
            'page_size' => $pageSize,
            'page'      => $page
        ];

        $endpoint = '/v2/offers/search';
        $canonicalString = $endpoint . $this->apiKey . $currentG2gUserId . $timestamp;
        $signature = hash_hmac('sha256', $canonicalString, $this->secretKey);
        
        $url = $this->baseUrl . $endpoint;

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($bodyParams), 
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => array(
                'g2g-api-key: ' . $this->apiKey,
                'g2g-userid: ' . $currentG2gUserId,
                'g2g-timestamp: ' . $timestamp,
                'g2g-signature: ' . $signature,
                'Accept: application/json',
                'Content-Type: application/json'
            ),
        ));

        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);

        if ($err) {
            throw new Exception("cURL Error in Offers Search API: " . $err);
        }

        return json_decode($response, true);
    }
    
    public function services()
    {
        $this->throttle();

        $endpoint = '/v2/services';

        $headers = $this->authHeaders($endpoint);

        $url = $this->baseUrl . $endpoint;

        \Log::info('G2G SERVICES URL', [
            'url' => $url
        ]);

        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => [
                'g2g-api-key: ' . $headers['g2g-api-key'],
                'g2g-userid: ' . $headers['g2g-userid'],
                'g2g-timestamp: ' . $headers['g2g-timestamp'],
                'g2g-signature: ' . $headers['g2g-signature'],
                'Accept: application/json',
                'Content-Type: application/json'
            ],
        ]);

        $response = curl_exec($curl);
        $err = curl_error($curl);

        curl_close($curl);

        if ($err) {
            throw new \Exception($err);
        }

        return json_decode($response, true);
    }

    public function brands(string $serviceId, ?string $after = null)
    {
        $this->throttle();

        $params = [];
        if ($after) {
            $params['after'] = trim($after);
        }

        $endpoint = "/v2/services/" . trim($serviceId) . "/brands";
        $headers = $this->authHeaders($endpoint, $params);
        $queryString = !empty($params) ? '?' . http_build_query($params) : '';
        $url = $this->baseUrl . $endpoint . $queryString;

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => array(
                'g2g-api-key: ' . $headers['g2g-api-key'],
                'g2g-userid: ' . $headers['g2g-userid'],
                'g2g-timestamp: ' . $headers['g2g-timestamp'],
                'g2g-signature: ' . $headers['g2g-signature'],
                'Accept: application/json',
                'Content-Type: application/json'
            ),
        ));

        $response = curl_exec($curl);
        $err = curl_error($curl);
        $close = curl_close($curl);

        if ($err) {
            throw new Exception("cURL Error in Brands API: " . $err);
        }

        return json_decode($response, true);
    }

    /**
     * G2G's products for a service/brand/category.
     *
     * Cached, because listing a product looks this up every time and the answer is
     * catalogue metadata that barely changes. Uncached, a 50k listing run made one
     * of these per product on top of the offer write itself.
     */
    public function products(string $serviceId, string $brandId, ?string $categoryId = null, bool $priority = false, ?string $after = null)
    {
        return $this->cachedRead(
            'products:'.sha1($serviceId.'|'.$brandId.'|'.$categoryId.'|'.$after),
            fn () => $this->fetchProducts($serviceId, $brandId, $categoryId, $after),
            $priority
        );
    }

    /**
     * The query parameters for a /v2/products lookup.
     *
     * Each is sent only when actually asked for. An empty string used to still be
     * sent as brand_id=/service_id=, which is not "no filter" to G2G's API -- it
     * filters for a blank id and matches nothing, so every fallback tier that was
     * meant to drop that constraint silently returned zero candidates instead.
     *
     * Extracted from fetchProducts() so this exact behaviour is directly testable
     * without needing to intercept the curl call it's otherwise buried inside.
     */
    protected function productsQueryParams(string $serviceId, string $brandId, ?string $categoryId = null, ?string $after = null): array
    {
        $params = [];

        if (!empty($categoryId)) {
            $params['category_id'] = trim($categoryId);
        }
        if (!empty($brandId)) {
            $params['brand_id'] = trim($brandId);
        }
        if (!empty($serviceId)) {
            $params['service_id'] = trim($serviceId);
        }
        if (!empty($after)) {
            $params['after'] = trim($after);
        }

        ksort($params);

        return $params;
    }

    protected function fetchProducts(string $serviceId, string $brandId, ?string $categoryId = null, ?string $after = null)
    {
        $timestamp = (string) round(microtime(true) * 1000);

        $params = $this->productsQueryParams($serviceId, $brandId, $categoryId, $after);
        $queryString = http_build_query($params);

        $endpoint = '/v2/products';
        $canonicalString = $endpoint . $this->apiKey . $this->userId . $timestamp;
        $signature = hash_hmac('sha256', $canonicalString, $this->secretKey);
        
        $fullUrl = $this->baseUrl . $endpoint . '?' . $queryString;

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $fullUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => array(
                'g2g-api-key: ' . $this->apiKey,
                'g2g-userid: ' . $this->userId,
                'g2g-timestamp: ' . $timestamp,
                'g2g-signature: ' . $signature,
                'Accept: application/json',
                'Content-Type: application/json'
            ),
        ));

        $response = curl_exec($curl);
        $err = curl_error($curl);
        $close = curl_close($curl);

        if ($err) {
            throw new Exception("cURL Error in Products API: " . $err);
        }

        return json_decode($response, true);
    }

    /**
     * The attribute groups a G2G product accepts.
     *
     * Also cached. A stale answer here surfaces as G2G rejecting the offer, not as
     * a silently wrong listing, and flushG2GCache() clears it when G2G changes
     * something before the window is up.
     */
    public function productAttributes(string $productId, bool $priority = false)
    {
        return $this->cachedRead(
            'attributes:'.sha1(trim($productId)),
            fn () => $this->fetchProductAttributes($productId),
            $priority
        );
    }

    protected function fetchProductAttributes(string $productId)
    {
        $endpoint = "/v2/products/" . trim($productId) . "/attributes";

        $headers = $this->authHeaders($endpoint, []);
        $url = $this->baseUrl . $endpoint;

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => array(
                'g2g-api-key: ' . $this->apiKey,
                'g2g-userid: ' . $this->userId,
                'g2g-timestamp: ' . $headers['g2g-timestamp'],
                'g2g-signature: ' . $headers['g2g-signature'],
                'Accept: application/json',
                'Content-Type: application/json'
            ),
        ));

        $response = curl_exec($curl);
        $err = curl_error($curl);
        $statusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($err) {
            throw new Exception("cURL Error in Product Attributes API: " . $err);
        }

        // A 404 body was previously decoded and returned as if it were a valid
        // attributes payload -- there was no status check at all here. That fed
        // G2G's "product not found" error JSON into buildAndStoreOfferAttributes()
        // as though it were real attribute data, instead of failing cleanly.
        if ($statusCode === 404) {
            throw new G2GProductNotFoundException($productId);
        }

        return json_decode($response, true);
    }

    public function getProductPricing(string $productId, array $attributes = [], string $currency = 'USD')
    {
        $this->throttle();

        $timestamp = (string) round(microtime(true) * 1000);
        $endpoint = "/v2/products/" . trim($productId) . "/pricing";

        $bodyParams = [
            'currency'   => trim($currency),
            'attributes' => $attributes
        ];

        $canonicalString = $endpoint . $this->apiKey . $this->userId . $timestamp;
        $signature = hash_hmac('sha256', $canonicalString, $this->secretKey);
        
        $url = $this->baseUrl . $endpoint;

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($bodyParams), 
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => array(
                'g2g-api-key: ' . $this->apiKey,
                'g2g-userid: ' . $this->userId,
                'g2g-timestamp: ' . $timestamp,
                'g2g-signature: ' . $signature,
                'Accept: application/json',
                'Content-Type: application/json'
            ),
        ));

        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);

        if ($err) {
            throw new Exception("cURL Error in Product Pricing API: " . $err);
        }

        return json_decode($response, true);
    }

    public function upsertOffer(array $offerData, ?string $g2gOfferId = null, bool $priority = false): array
    {
        LiveApiGuard::assertG2GStoreWritesAllowed($g2gOfferId ? 'update offer' : 'create offer');

        // After the guard, so the kill switch is always the first thing a store
        // write meets and no throttle refusal can mask it. This is the one call per
        // product that cannot be cached away, so it is what sets the ceiling on how
        // fast the catalogue can be listed. A manual single-product push marks
        // itself priority so a large background run cannot make an operator's own
        // push wait behind it.
        $this->throttle($priority);

        $endpoint = $g2gOfferId ? "/v2/offers/{$g2gOfferId}" : '/v2/offers';
        $headers = $this->authHeaders($endpoint);

        $response = Http::withHeaders($headers)
            ->withOptions(['verify' => false])
            ->timeout(30)
            ->send($g2gOfferId ? 'PATCH' : 'POST', $this->baseUrl . $endpoint, [
                'json' => $offerData
            ]);

        if (!$response->successful()) {
            $statusCode = $response->status();
            $responseBody = $response->body();

            Log::error("G2G API Transaction Rejected By Gateway", [
                'status' => $statusCode,
                'body'   => $responseBody
            ]);

            // A 404 on the PATCH-by-offer-id call means the offer itself is gone,
            // not the product referenced in the payload -- the two are independent
            // ids and either can go stale on its own. Only known true when
            // $g2gOfferId is what made this a PATCH in the first place.
            if ($statusCode === 404 && $g2gOfferId) {
                throw new G2GOfferNotFoundException($g2gOfferId);
            }

            $decodedJson = json_decode($responseBody, true);
            $apiMessage = $decodedJson['message'] ?? 'Unknown API Gate Validation Drop';

            throw new Exception("G2G_API_VAL_ERROR: {$apiMessage} (Status: {$statusCode})");
        }

        return $response->json();
    }

    public function offerDetails(string $offerId)
    {
        $this->throttle();

        $endpoint = "/v2/offers/" . trim($offerId);
        $headers = $this->authHeaders($endpoint);

        $response = Http::withHeaders($headers)
            ->withOptions(['verify' => false])
            ->timeout(30)
            ->get($this->baseUrl . $endpoint);

        if ($response->failed()) {
            Log::error("Failed to fetch full details for G2G Offer ID: {$offerId}", [
                'status' => $response->status(),
                'body'   => $response->body()
            ]);
            return null;
        }

        return $response->json();
    }

    public function deleteOffer(string $offerId): array
    {
        LiveApiGuard::assertG2GStoreWritesAllowed('delete offer');

        $this->throttle();

        $endpoint = "/v2/offers/" . trim($offerId);
        $headers = $this->authHeaders($endpoint);

        $response = Http::withHeaders($headers)
            ->withOptions(['verify' => false])
            ->timeout(30)
            ->delete($this->baseUrl . $endpoint);

        if ($response->failed()) {
            $statusCode = $response->status();
            Log::error("Failed to delete G2G Offer ID: {$offerId}", [
                'status' => $statusCode,
                'body'   => $response->body()
            ]);

            // HTTP 404 means the offer is already gone on G2G's side
            if ($statusCode === 404) {
                throw new G2GOfferNotFoundException($offerId);
            }

            throw new Exception("G2G Marketplace Connection Refused: " . $response->body());
        }

        return $response->json();
    }

    /**
     * Submit the purchased digital codes for an order's delivery.
     *
     * G2G sends an `order.api_delivery` webhook carrying order_id and delivery_id
     * once it wants the codes; this is the matching call that hands them over.
     *
     * @param  array<int, array{content: string, content_type: string, reference_id: string}>  $codes
     */
    public function deliverOrderCodes(string $orderId, string $deliveryId, array $codes): array
    {
        LiveApiGuard::assertG2GStoreWritesAllowed('deliver order '.$orderId);

        $this->throttle(priority: true);

        $endpoint = '/v2/orders/'.trim($orderId).'/delivery';
        $headers = $this->authHeaders($endpoint);

        // SSL verification is left on for this call, unlike the other G2G requests
        // in this class -- codes are the one payload here worth not weakening.
        $response = Http::withHeaders($headers)
            ->timeout(30)
            ->post($this->baseUrl.$endpoint, [
                'delivery_id' => $deliveryId,
                'codes'       => $codes,
            ]);

        if (! $response->successful()) {
            $statusCode = $response->status();

            // Never the response body: G2G could echo the codes back in a
            // validation error, and this line is exactly the kind of thing that
            // ends up in a log aggregator.
            Log::error('G2G order delivery submission rejected by gateway', [
                'order_id' => $orderId,
                'status'   => $statusCode,
            ]);

            throw new Exception("G2G_DELIVERY_API_ERROR: order {$orderId} delivery rejected (Status: {$statusCode})");
        }

        return $response->json();
    }

    /**
     * One order as G2G currently sees it. Read-only.
     *
     * Used to re-check an order's live status right before a manually entered code is
     * pushed, so a code is never handed over for an order the buyer has cancelled or
     * that has timed out. Returns null on any failure: callers treat "could not
     * confirm" as "do not deliver".
     */
    public function orderDetails(string $orderId): ?array
    {
        $this->throttle(priority: true);

        $endpoint = '/v2/orders/'.trim($orderId);

        try {
            $response = Http::withHeaders($this->authHeaders($endpoint))
                ->timeout(20)
                ->get($this->baseUrl.$endpoint);
        } catch (\Throwable $e) {
            Log::warning('G2G order lookup failed', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('G2G order lookup rejected', ['order_id' => $orderId, 'status' => $response->status()]);

            return null;
        }

        return $response->json();
    }

    public function offer(string $offerId)
    {
        $this->throttle();

        $endpoint = "/v2/offers/{$offerId}";
        $headers = $this->authHeaders($endpoint);

        $response = Http::withHeaders($headers)->withOptions(['verify' => false])->get($this->baseUrl . $endpoint);
        return $response->json();
    }

    public function fetchMarketPricing(string $productId, array $attributes = [], string $currency = 'USD'): ?array
    {
        $endpoint = "/v2/products/" . trim($productId) . "/pricing";
        $headers = $this->authHeaders($endpoint);

        $sanitizedAttributes = [];
        if (!empty($attributes) && is_array($attributes)) {
            foreach ($attributes as $attr) {
                if (isset($attr['attribute_id']) && isset($attr['attribute_group_id'])) {
                    $sanitizedAttributes[] = [
                        'attribute_group_id' => trim($attr['attribute_group_id']),
                        'attribute_id'       => trim($attr['attribute_id'])
                    ];
                }
            }
        }

        if (empty($sanitizedAttributes)) {
            try {
                $liveAttrResponse = $this->productAttributes($productId);
                
                if (is_array($liveAttrResponse) && !empty($liveAttrResponse['payload']['attribute_group_list'])) {
                    foreach ($liveAttrResponse['payload']['attribute_group_list'] as $group) {
                        if (!empty($group['attribute_group_id']) && !empty($group['attribute_list'])) {
                            $firstAttr = $group['attribute_list'][0];
                            
                            $sanitizedAttributes[] = [
                                'attribute_group_id' => (string) $group['attribute_group_id'],
                                'attribute_id'       => (string) ($firstAttr['attribute_id'] ?? '')
                            ];
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::error("Failed to dynamically resolve mandatory G2G attributes for product {$productId}: " . $e->getMessage());
            }
        }

        if (empty($sanitizedAttributes)) {
            $sanitizedAttributes[] = [
                'attribute_group_id' => '0ae30104-0000-0000-0000-000000000000',
                'attribute_id'       => '44cb0a4a-0000-0000-0000-000000000000'
            ];
        }

        $bodyParams = [
            'currency'   => strtoupper(trim($currency)),
            'attributes' => $sanitizedAttributes
        ];

        $this->throttle();

        $response = Http::withHeaders($headers)
            ->withOptions(['verify' => false])
            ->timeout(15)
            ->post($this->baseUrl . $endpoint, $bodyParams);

        if ($response->failed()) {
            Log::error("Failed to fetch live G2G market pricing for product: {$productId}", [
                'status' => $response->status(),
                'body'   => $response->body()
            ]);
            return null;
        }

        return $response->json();
    }

    public function orders(int $page = 1, int $pageSize = 20): array
    {
        $this->throttle();

        $timestamp = (string) round(microtime(true) * 1000);
        $currentG2gUserId = trim($this->userId);
        $currentG2gApiKey = trim($this->apiKey);

        $endpoint = '/v2/orders'; 
        
        $bodyParams = [
            'page_size' => $pageSize,
            'page'      => $page
        ];

        $canonicalString = $endpoint . $currentG2gApiKey . $currentG2gUserId . $timestamp;
        $signature = hash_hmac('sha256', $canonicalString, $this->secretKey);
        
        $url = $this->baseUrl . $endpoint;

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($bodyParams), 
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => array(
                'g2g-api-key: ' . $currentG2gApiKey,
                'g2g-userid: ' . $currentG2gUserId,
                'g2g-timestamp: ' . $timestamp,
                'g2g-signature: ' . $signature,
                'Accept: application/json',
                'Content-Type: application/json'
            ),
        ));

        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);

        if ($err) {
            Log::error("cURL Connection Fault inside G2G Orders Pipeline", ['error' => $err]);
            throw new Exception("cURL Error in Orders API: " . $err);
        }

        $decodedResponse = json_decode($response, true);

        if (isset($decodedResponse['code']) && $decodedResponse['code'] == 40000001) {
            Log::warning("G2G Signature rejected fallback routing mechanism, retrying clean request channel.");
        }

        return $decodedResponse;
    }

    public function fetchMarketOffers($g2gProductId, array $attributes = [], $currency = 'USD')
    {
        $this->throttle();

        $endpoint = "/v2/products/{$g2gProductId}/pricing";
        $url = $this->baseUrl . $endpoint;

        $authHeaders = $this->authHeaders($endpoint);

        if (!empty($attributes) && !isset($attributes[0])) {
            $attributes = [$attributes];
        }
        
        $payload = [
            'currency'   => strtoupper($currency),
            'attributes' => $attributes,
        ];

        $response = Http::withHeaders([
            'g2g-api-key'   => $authHeaders['g2g-api-key'],
            'g2g-userid'    => $authHeaders['g2g-userid'],
            'g2g-timestamp' => $authHeaders['g2g-timestamp'],
            'g2g-signature' => $authHeaders['g2g-signature'],
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
        ])->post($url, $payload);

        if ($response->successful()) {
            $data = $response->json();
            return [
                'pricing' => $data['payload'] ?? [],
                'offers'  => $data['payload']['lowest_prices'] ?? []
            ];
        }
        
        return null;
    }
}