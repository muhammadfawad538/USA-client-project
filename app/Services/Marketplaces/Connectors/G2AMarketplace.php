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

        if (! $response->successful()) {
            return ['success' => false, 'error' => $this->errorFrom($response->json())];
        }

        return [
            'success'  => true,
            'offer_id' => $response->json('data.offerId') ?? $response->json('id'),
            'existing' => false,
        ];
    }

    public function updateOffer(string $offerId, array $offer): array
    {
        LiveApiGuard::assertG2AStoreWritesAllowed('update offer '.$offerId);

        $response = $this->client(priority: true)->put('/v3/sales/offers/'.$offerId, [
            'offerType' => self::OFFER_TYPE,
            'variants'  => [$this->variant($offer)],
        ]);

        return $response->successful()
            ? ['success' => true, 'offer_id' => $offerId]
            : ['success' => false, 'error' => $this->errorFrom($response->json())];
    }

    public function deleteOffer(string $offerId): array
    {
        LiveApiGuard::assertG2AStoreWritesAllowed('delete offer '.$offerId);

        $response = $this->client(priority: true)->delete('/v3/sales/offers/'.$offerId);

        return $response->successful()
            ? ['success' => true]
            : ['success' => false, 'error' => $this->errorFrom($response->json())];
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
