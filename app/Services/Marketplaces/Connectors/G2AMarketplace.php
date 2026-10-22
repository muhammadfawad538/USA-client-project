<?php

namespace App\Services\Marketplaces\Connectors;

use App\Services\ApiThrottle;
use App\Services\LiveApiGuard;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * G2A — a place we sell, alongside G2G and Eneba.
 *
 * Corrected on 24 Aug. This was briefly built as a supplier, on a misreading of
 * "import API": from a seller's side that phrase means importing *our* products into
 * G2A's catalogue, not buying from theirs. The client was clear — "we are definitely
 * only selling on their platform" — so it belongs here with the marketplaces.
 *
 * Two things to know before changing it:
 *
 *   1. The same credentials authenticate against `api.g2a.com` as well as
 *      `sandboxapi.g2a.com`, with no key prefix or flag telling them apart. The base
 *      URL is the only thing between a test and a live listing, and G2A charges per
 *      offer created. Hence the sandbox default and a live-write guard on top.
 *
 *   2. Their token lasts 300 seconds, far shorter than anything else here.
 *
 * The offer schema below was confirmed against their sandbox by submitting partial
 * payloads and reading the validation errors, because it is not what the shape of
 * their GET response implies: `price` is an object keyed `retail`, not a scalar, and
 * `price.amount`/`price.currency` is rejected outright.
 */
class G2AMarketplace
{
    public const MARKETPLACE = 'g2a';

    /** G2A publishes no figure. Conservative until one is known. */
    private const REQUESTS_PER_MINUTE = 30;

    /** Their token expires in 300 seconds; renewed early to avoid racing it. */
    private const TOKEN_TTL_SECONDS = 240;

    /** The only offer type their sandbox accepts; "keys" is rejected as oneof. */
    public const OFFER_TYPE = 'dropshipping';

    /**
     * How many times waitForJob() polls GET /v3/jobs/{jobId} before giving
     * up -- confirmed against Import API 3.389.1 that offer create/update is
     * asynchronous (202 + jobId, never the offer itself in the same
     * response). A job that never resolves within this budget is reported
     * as a failure, never guessed at as a success.
     */
    private const JOB_POLL_MAX_ATTEMPTS = 5;

    /** Delay between poll attempts. Short, since G2A's own jobs are expected to resolve quickly for a single offer. */
    private const JOB_POLL_DELAY_SECONDS = 2;

    public function isConfigured(): bool
    {
        return ! empty($this->config('api_hash')) && ! empty($this->config('api_secret'));
    }

    public function baseUrl(): string
    {
        $url = trim((string) config('services.g2a.base_url'));

        return rtrim($url === '' ? 'https://sandboxapi.g2a.com' : $url, '/');
    }

    /**
     * Whether this is pointed at the sandbox.
     *
     * Read from the host rather than a config flag. A flag can say sandbox while the
     * URL says otherwise, and the URL is what decides whether an offer goes live.
     */
    public function isSandbox(): bool
    {
        return str_contains($this->baseUrl(), 'sandbox');
    }

    private function config(string $key, $default = null)
    {
        $value = \App\Models\Settings::credential('g2a_'.$key) ?? config('services.g2a.'.$key, $default);

        return ($value === null || $value === '') ? $default : $value;
    }

    /**
     * A bearer token, reused until shortly before it expires.
     *
     * Keyed by the client id and the host together: one set of credentials works on
     * both environments, so a key without the host could hand a sandbox call a
     * production token.
     */
    public function accessToken(): string
    {
        $cacheKey = 'g2a-token:'.substr(sha1($this->config('api_hash').'|'.$this->baseUrl()), 0, 16);

        return Cache::remember($cacheKey, now()->addSeconds(self::TOKEN_TTL_SECONDS), function () {
            $response = Http::timeout(30)->asForm()->post($this->baseUrl().'/oauth/token', [
                'grant_type'    => 'client_credentials',
                'client_id'     => $this->config('api_hash'),
                'client_secret' => $this->config('api_secret'),
            ]);

            $token = $response->json('access_token');

            if (! $token) {
                throw new \RuntimeException(
                    'G2A refused the credentials (HTTP '.$response->status().'). '
                    .'Check the API hash and secret against the environment in the base URL.'
                );
            }

            return $token;
        });
    }

    private function client(bool $priority = false): PendingRequest
    {
        $retryAfter = (new ApiThrottle('marketplace:g2a', self::REQUESTS_PER_MINUTE))->take($priority);

        if ($retryAfter !== null) {
            throw new \App\Services\Exceptions\ApiRateLimitException('g2a', $retryAfter);
        }

        return Http::timeout(60)
            ->withToken($this->accessToken())
            ->acceptJson()
            ->baseUrl($this->baseUrl());
    }

    // ----------------------------------------------------------------- reads

    /**
     * Our own offers on G2A.
     *
     * Reads are unguarded: they create nothing and cost nothing.
     */
    public function offers(array $filters = []): array
    {
        try {
            return (array) $this->client()->get('/v3/sales/offers', $filters)->json('data', []);
        } catch (\Throwable $e) {
            Log::error('[G2A] Could not read offers: '.$e->getMessage());

            return [];
        }
    }

    /**
     * G2A's own seller-facing product catalogue -- GET /v1/products.
     * Confirmed live against sandbox: {total, page, docs[]}, a fixed page
     * size of 20, no page-size parameter documented. Supported filters per
     * the official docs: page, id, minQty, minPriceFrom, minPriceTo,
     * includeOutOfStock, updatedAtFrom, updatedAtTo.
     *
     * Unlike offers() (which unwraps straight to the inner list), this
     * returns the full decoded response -- a paginated walk needs `docs`
     * to know what it fetched, but nothing here assumes `total`/`page` are
     * reliable enough to use as anything but informational; a caller
     * should still stop on an empty/short page rather than trust a
     * computed page count. Reads are unguarded: they create nothing and
     * cost nothing.
     *
     * A rate-limit refusal is deliberately NOT swallowed here, unlike a
     * generic failure -- a paginated catalogue walk (ProcessG2AProductsSync)
     * needs to tell "throttled, come back later" apart from "a page
     * genuinely failed," the same distinction ProcessG2GProductsSync's own
     * G2GService calls already preserve.
     */
    public function products(array $filters = []): array
    {
        try {
            return (array) $this->client()->get('/v1/products', $filters)->json();
        } catch (\App\Services\Exceptions\ApiRateLimitException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[G2A] Could not read products: '.$e->getMessage());

            return [];
        }
    }

    // ------------------------------------------------------ orders (reads)

    /**
     * Our own orders on G2A -- GET /v4/sales/orders / GET /v4/sales/orders/{id}.
     *
     * Confirmed directly by the client against G2A's official Import/Merchant
     * API docs: the endpoint paths and that the response carries order items
     * and a status enum including delivery/completed/refunded. The exact
     * field names inside each order/item (offer id, product id, quantity,
     * whether status is per-order or per-item) were not confirmed beyond
     * that, so nothing here assumes a shape for them -- the raw decoded
     * response is returned as-is, the same way products() does, and it is
     * the caller's job to read only fields it has actually seen in a real
     * response rather than ones this method would otherwise have to guess.
     *
     * Reads are unguarded: they create nothing and cost nothing, the same
     * reasoning offers()/products() already rely on.
     */
    public function orders(array $filters = []): array
    {
        try {
            return (array) $this->client()->get('/v4/sales/orders', $filters)->json();
        } catch (\App\Services\Exceptions\ApiRateLimitException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[G2A] Could not read orders: '.$e->getMessage());

            return [];
        }
    }

    public function order(string $orderId): array
    {
        try {
            return (array) $this->client()->get('/v4/sales/orders/'.trim($orderId))->json();
        } catch (\Throwable $e) {
            Log::error('[G2A] Could not read order '.$orderId.': '.$e->getMessage());

            return [];
        }
    }

    /*
     * No reservation/order/inventory methods belong here.
     *
     * An earlier version of this class briefly called POST /reservation,
     * PUT|DELETE /reservation/{id}, POST /order and GET /order/{id}/inventory
     * as *outbound* requests to G2A, on the same misreading this class's own
     * top docblock already warns about once before. The official G2A User
     * Guide's own "Dropshipping flow" diagram confirms the opposite: G2A is
     * the HTTP client for that contract, and the merchant (DigVault) is the
     * server G2A calls into for stock reservation and order confirmation.
     * That inbound contract is implemented in
     * App\Http\Controllers\G2A\MerchantApiController and
     * App\Services\Fulfilment\G2AReservationService instead -- nothing here
     * calls out to G2A for it.
     */

    // ---------------------------------------------------------------- writes

    /**
     * Put an offer on G2A.
     *
     * Guarded twice over, because this is the call that costs money: G2A charges per
     * offer created, so a catalogue-wide run against the live host would spend before
     * a single sale. Nothing here executes unless live store writes are explicitly
     * enabled for this environment.
     *
     * A 409 is not a failure. G2A allows one offer per product and answers a repeat
     * with the existing offer id, which is precisely what an idempotent create should
     * do — so it is reported as success carrying that id.
     *
     * Confirmed against Import API 3.389.1: a plain accepted request answers
     * 202 with a jobId, not the offer itself -- waitForJob() polls
     * GET /v3/jobs/{jobId} until the offer id is actually known. The direct
     * 2xx-with-offerId branch below is kept only as a defensive fallback for
     * an unexpected synchronous response shape; it is never the assumed path.
     *
     * @param  array{product_id: string, price: float|string, quantity?: int, active?: bool, visibility?: string}  $offer
     */
    public function createOffer(array $offer): array
    {
        LiveApiGuard::assertG2AStoreWritesAllowed('create an offer');

        $response = $this->client(priority: true)->post('/v3/sales/offers', [
            'offerType' => self::OFFER_TYPE,
            'variants'  => [$this->variant($offer)],
        ]);

        if ($response->status() === 409) {
            return [
                'success'  => true,
                'offer_id' => $response->json('data.offerId'),
                'existing' => true,
            ];
        }

        if ($response->status() === 202) {
            $result = $this->resolveAcceptedJob($response, 'create an offer');

            return $result['success']
                ? ['success' => true, 'offer_id' => $result['offer_id'], 'existing' => false]
                : $result;
        }

        if (! $response->successful()) {
            return ['success' => false, 'error' => $this->errorFrom($response->json())];
        }

        return [
            'success'  => true,
            'offer_id' => $response->json('data.offerId') ?? $response->json('id'),
            'existing' => false,
        ];
    }

    /**
     * Confirmed against Import API 3.389.1: PATCH, not PUT -- and, like
     * create, a 202 + jobId rather than an immediate result.
     */
    public function updateOffer(string $offerId, array $offer): array
    {
        LiveApiGuard::assertG2AStoreWritesAllowed('update offer '.$offerId);

        $response = $this->client(priority: true)->patch('/v3/sales/offers/'.$offerId, [
            'offerType' => self::OFFER_TYPE,
            'variants'  => [$this->variant($offer)],
        ]);

        if ($response->status() === 202) {
            $result = $this->resolveAcceptedJob($response, 'update offer '.$offerId, $offerId);

            return $result['success']
                ? ['success' => true, 'offer_id' => $result['offer_id'] ?? $offerId]
                : $result;
        }

        return $response->successful()
            ? ['success' => true, 'offer_id' => $offerId]
            : ['success' => false, 'error' => $this->errorFrom($response->json())];
    }

    /**
     * Confirmed against Import API 3.389.1 -- the documented contract:
     *
     *   PATCH /v3/sales/offers/{offerId}
     *   {"offerType": "dropshipping", "variant": {"active": false, "archive": true}}
     *   -> 202 {"data": {"jobId": "..."}}
     *
     * A singular `variant` object, not the `variants` array create()/
     * updateOffer() send -- confirmed distinct for this operation.
     */
    public function archiveOffer(string $offerId): array
    {
        LiveApiGuard::assertG2AStoreWritesAllowed('archive offer '.$offerId);

        $response = $this->client(priority: true)->patch('/v3/sales/offers/'.$offerId, [
            'offerType' => self::OFFER_TYPE,
            'variant'   => ['active' => false, 'archive' => true],
        ]);

        if ($response->status() === 202) {
            $result = $this->resolveAcceptedJob($response, 'archive offer '.$offerId, $offerId);

            return $result['success'] ? ['success' => true, 'offer_id' => $offerId] : $result;
        }

        return $response->successful()
            ? ['success' => true, 'offer_id' => $offerId]
            : ['success' => false, 'error' => $this->errorFrom($response->json())];
    }

    /**
     * Confirmed against Import API 3.389.1 -- its own, independent,
     * documented operation, not something that requires archiveOffer()
     * first (an earlier version of this method assumed an archive-first
     * rule that was never actually confirmed; corrected here):
     *
     *   DELETE /v3/sales/offers/{offerId}
     *   -> 200 {"data": {"jobId": "..."}}
     *
     * Note the 200, not 202 -- still async, just a different status code
     * than create/update/archive use for the same "accepted, track the
     * job" shape.
     */
    public function deleteOffer(string $offerId): array
    {
        LiveApiGuard::assertG2AStoreWritesAllowed('delete offer '.$offerId);

        $response = $this->client(priority: true)->delete('/v3/sales/offers/'.$offerId);

        if (! $response->successful()) {
            return ['success' => false, 'error' => $this->errorFrom($response->json())];
        }

        $jobId = $response->json('data.jobId') ?? $response->json('jobId');

        // No jobId on an otherwise-successful response is a valid,
        // synchronous-success shape here -- unlike create/update/archive,
        // where an accepted-without-a-job-id response is itself an error
        // (see resolveAcceptedJob()), a 200 with nothing further to track
        // plainly means the delete already happened.
        if (! $jobId) {
            return ['success' => true];
        }

        $result = $this->waitForJob((string) $jobId, $offerId);

        return $result['success'] ? ['success' => true] : $result;
    }

    /**
     * Resolve a 202-accepted response into a real result, by polling
     * GET /v3/jobs/{jobId} until the job succeeds, reports failure, or the
     * poll budget runs out. An accepted response with no job id to track
     * is itself reported as a failure here -- unlike deleteOffer()'s own
     * 200 case, create/update/archive's confirmed contract is specifically
     * "202 means there is a job id," so the absence of one is a genuine
     * protocol violation, not an alternate success shape.
     *
     * @param  ?string  $knownOfferId  Passed for update/archive/delete, where
     *                                 the offer id is already known going in
     *                                 -- the job completing without restating
     *                                 it is not a failure, there is simply
     *                                 nothing new to learn. Left null only for
     *                                 create(), which has no id to fall back
     *                                 on and must learn one from the job.
     */
    private function resolveAcceptedJob($response, string $operation, ?string $knownOfferId = null): array
    {
        $jobId = $response->json('data.jobId') ?? $response->json('jobId');

        if (! $jobId) {
            return [
                'success' => false,
                'error'   => "G2A accepted the request to {$operation} but returned no job id to track it.",
            ];
        }

        return $this->waitForJob((string) $jobId, $knownOfferId);
    }

    private function waitForJob(string $jobId, ?string $knownOfferId = null): array
    {
        for ($attempt = 0; $attempt < self::JOB_POLL_MAX_ATTEMPTS; $attempt++) {
            if ($attempt > 0) {
                usleep(self::JOB_POLL_DELAY_SECONDS * 1_000_000);
            }

            $response = $this->client()->get('/v3/jobs/'.$jobId);

            if (! $response->successful()) {
                return ['success' => false, 'error' => $this->errorFrom($response->json())];
            }

            $status = strtolower((string) ($response->json('status') ?? $response->json('state') ?? ''));

            if (in_array($status, ['failed', 'error'], true)) {
                return ['success' => false, 'error' => $this->errorFrom($response->json()) ?: "G2A's job {$jobId} failed."];
            }

            $offerId = $response->json('data.offerId') ?? $response->json('offerId') ?? $response->json('data.id');

            if ($offerId !== null) {
                return ['success' => true, 'offer_id' => $offerId];
            }

            if (in_array($status, ['completed', 'done', 'success', 'finished'], true)) {
                if ($knownOfferId !== null) {
                    return ['success' => true, 'offer_id' => $knownOfferId];
                }

                // The job says it is done but carried no offer id this class
                // recognises, and there is no already-known id to fall back
                // on (this only happens for create()) -- reported as a
                // genuine failure rather than assumed successful on a
                // status word alone.
                return [
                    'success' => false,
                    'error'   => "G2A reported job {$jobId} finished but did not return an offer id.",
                ];
            }
        }

        return [
            'success' => false,
            'error'   => "G2A's job {$jobId} did not finish within the poll budget.",
        ];
    }

    /**
     * One variant in the shape G2A validates against.
     *
     * Prices are strings and live under `price.retail`. Sending `price.amount` with a
     * currency — the obvious guess, and what their GET response looks like — is
     * rejected with `variant.price.retail: invalid_value`.
     */
    public function variant(array $offer): array
    {
        return [
            'productId'  => (string) $offer['product_id'],
            'active'     => $offer['active'] ?? true,
            'visibility' => $offer['visibility'] ?? 'retail',
            'price'      => ['retail' => number_format((float) $offer['price'], 2, '.', '')],
            'inventory'  => ['size' => max(1, (int) ($offer['quantity'] ?? 1))],
        ];
    }

    private function errorFrom(?array $payload): string
    {
        foreach ((array) ($payload['errors'] ?? []) as $error) {
            if (isset($error['field'], $error['code'])) {
                return $error['field'].' '.$error['code'];
            }
        }

        return $payload['message'] ?? 'G2A rejected the request.';
    }
}
