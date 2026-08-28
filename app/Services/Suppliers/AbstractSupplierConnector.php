<?php

namespace App\Services\Suppliers;

use App\Models\Settings;
use App\Services\ApiThrottle;
use App\Services\LiveApiGuard;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Exceptions\SupplierException;
use App\Services\Suppliers\Exceptions\SupplierNotConfiguredException;
use App\Services\Suppliers\Exceptions\SupplierRateLimitException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared behaviour for every supplier connector.
 *
 * Concentrating this here means each integration only has to describe its own API,
 * and the rules that protect real money are applied uniformly rather than
 * remembered five separate times:
 *
 *   - read calls retry, purchases never do
 *   - a purchase is refused unless the live-order guard is open
 *   - requests are throttled before a supplier's limit is hit, not after
 *   - failures are logged with enough context to diagnose, minus the secrets
 */
abstract class AbstractSupplierConnector implements SupplierConnector
{
    /** Requests allowed per minute. Override per supplier once limits are known. */
    protected int $requestsPerMinute = 60;

    protected int $readTimeoutSeconds = 60;

    protected int $orderTimeoutSeconds = 120;

    /** Retries for safe, repeatable reads only. */
    protected int $readRetries = 3;

    /** Set by attempt(), so callers can tell an empty result from an unread one. */
    protected bool $lastReadFailed = false;

    /**
     * How far through the catalogue the last walk got.
     *
     * A sync that stops on a rate limit is resumed by re-dispatching the job, and
     * without this the walk simply began again at page one. On a small catalogue
     * that is invisible; on Keybin's fifty thousand products at twenty requests a
     * minute it meant the same opening pages were imported over and over and the
     * run never finished — it died on its retry deadline having covered about two
     * percent.
     */
    protected int $catalogPosition = 1;

    /** The page a resumed walk should start from. */
    public function catalogPosition(): int
    {
        return $this->catalogPosition;
    }

    abstract protected function baseUrl(): string;

    /** Auth headers for this supplier. Never logged. */
    abstract protected function authHeaders(): array;

    public function displayName(): string
    {
        return ucfirst($this->key());
    }

    /**
     * A configuration value for this supplier.
     *
     * The settings table is consulted first, then `config()`. That ordering is what
     * makes rotating a credential from the dashboard actually take effect: without
     * it a key changed on screen would be saved and then ignored, because the
     * connector would still be reading the deployed `.env`.
     *
     * Settings are keyed by convention, `{supplier}_{path}`, so `zendit_api_key`
     * overrides `services.zendit.api_key` with nothing to register per supplier.
     */
    protected function config(?string $path = null, $default = null)
    {
        if ($path !== null) {
            $fromSettings = Settings::credential($this->key().'_'.$path);

            if ($fromSettings !== null && $fromSettings !== '') {
                return $fromSettings;
            }
        }

        $key   = 'services.'.$this->key().($path ? '.'.$path : '');
        $value = config($key, $default);

        // A key present but blank is not a value. `.env` entries are routinely left
        // empty rather than removed, and config() only applies its default when the
        // key is missing entirely — so an empty G2A_BASE_URL produced an empty base
        // URL rather than the sandbox default, and every call went nowhere.
        return ($value === null || $value === '') ? $default : $value;
    }

    /**
     * A retrying client for reads.
     *
     * Safe here precisely because these calls change nothing at the supplier.
     */
    protected function readClient(): PendingRequest
    {
        $this->assertConfigured();
        $this->throttle(forOrder: false);

        return Http::timeout($this->readTimeoutSeconds)
            ->retry($this->readRetries, 1000, $this->worthRetrying(...))
            ->withHeaders($this->authHeaders())
            ->baseUrl($this->baseUrl());
    }

    /**
     * Whether a failed read is worth trying again.
     *
     * Retrying everything meant retrying the definitive answers too. A brand Zendit
     * does not have answers 404, and asking three times with a second between each
     * turned one settled question into three requests and two seconds of waiting —
     * against a ten-a-minute ceiling that is most of the budget spent on lookups
     * whose answer was already known.
     *
     * A connection fault or a 5xx may well succeed on a second go. A 404 or a 400
     * will not, and a 429 is handled by the throttle rather than by hammering.
     */
    protected function worthRetrying(Throwable $e): bool
    {
        if (! $e instanceof RequestException) {
            // A connection or timeout fault, which is exactly what retries are for.
            return true;
        }

        $status = $e->response->status();

        return $status >= 500;
    }

    /**
     * A non-retrying client for purchases.
     *
     * Deliberately without retry(): a POST that reaches the supplier and then times
     * out on the way back is indistinguishable from one that never arrived, and
     * repeating it buys the product twice.
     */
    protected function orderClient(): PendingRequest
    {
        $this->assertConfigured();
        LiveApiGuard::assertSupplierOrdersAllowed($this->displayName());
        $this->throttle(forOrder: true);

        return Http::timeout($this->orderTimeoutSeconds)
            ->withHeaders($this->authHeaders())
            ->baseUrl($this->baseUrl());
    }

    protected function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw SupplierNotConfiguredException::for($this->key());
        }
    }

    /**
     * Hold back before the supplier's limit is reached.
     *
     * The plan calls for tracking request counts per supplier and pausing as the
     * limit approaches, rather than firing until a 429 comes back — a rejected
     * batch mid-sync leaves the catalog half updated.
     */
    protected function throttle(bool $forOrder = false): void
    {
        $retryAfter = $this->apiThrottle()->take(priority: $forOrder);

        if ($retryAfter === null) {
            return;
        }

        Log::warning('[SUPPLIER THROTTLE] Holding back to stay under the rate limit.', [
            'supplier'    => $this->key(),
            'limit'       => $forOrder ? $this->requestsPerMinute() : $this->readCeiling(),
            'for_order'   => $forOrder,
            'retry_after' => $retryAfter,
        ]);

        throw new SupplierRateLimitException($this->key(), $retryAfter);
    }

    /**
     * The shared budget for this supplier.
     *
     * Built per call rather than held, because requestsPerMinute is a property a
     * subclass may override and a cached instance would keep the base value.
     */
    protected function apiThrottle(): ApiThrottle
    {
        return new ApiThrottle('supplier:'.$this->key(), $this->requestsPerMinute());
    }

    /**
     * How hard this connector is allowed to push, per minute.
     *
     * Settable per supplier without touching code, and with a global floor on top,
     * so a full re-import can be told to take its time. A supplier's own limit is
     * still respected: this can only ever slow a connector down, never speed it past
     * the ceiling the class declares, because a higher number here would just move
     * the refusals from our side to theirs.
     */
    /**
     * Whether this connector can pick a walk up where it left off.
     *
     * False by default, and that default is the safe one. A walk is imported in
     * slices, and handing over to the next slice is only sound if the connector can
     * be told where to restart. One that cannot simply begins again, so slicing it
     * produces an endless loop over the opening pages rather than a finished import.
     *
     * Relograde, Reloadly and CodesWholesale all ignore `start_page`. It never showed
     * because their catalogues are small enough to finish inside one slice; the
     * moment a rate ceiling made them slower than that, they looped.
     */
    public function supportsResume(): bool
    {
        return false;
    }

    protected function requestsPerMinute(): int
    {
        $configured = (int) config('services.'.$this->key().'.requests_per_minute', 0);
        $global     = (int) config('services.sync.requests_per_minute', 0);

        // Set by suppliers:resync-all for the length of a sweep, so a slow full
        // re-import does not need a deploy to arrange or to undo.
        $sweep = (int) \Illuminate\Support\Facades\Cache::get('sync:rate_limit', 0);

        $limit = $this->requestsPerMinute;

        foreach ([$configured, $global, $sweep] as $candidate) {
            if ($candidate > 0) {
                $limit = min($limit, $candidate);
            }
        }

        return max(1, $limit);
    }

    /**
     * How many requests a *read* may use, leaving the rest for purchases.
     *
     * Catalogue syncs and purchases share one budget, because the supplier's limit
     * is per account and does not care what we are doing. Without a reserve, a large
     * catalogue sync uses the whole minute and the next customer order — already
     * paid for on the marketplace — is refused by our own throttle. The client
     * raised exactly this when asking about 50k products causing delayed orders.
     */
    protected function readCeiling(): int
    {
        return $this->apiThrottle()->backgroundCeiling();
    }

    /** Requests per minute held back for purchases. */
    protected function orderReserve(): int
    {
        return $this->apiThrottle()->reserve();
    }

    /**
     * Run a read that should never take the whole sync down with it.
     *
     * The plan is explicit that a supplier being unavailable must not modify
     * existing product data — so the fallback is returned untouched and the failure
     * is logged for the next scheduled run to retry.
     *
     * @template T
     * @param  callable():T  $operation
     * @param  T  $fallback
     * @return T
     */
    protected function attempt(string $operation, callable $callback, $fallback = null)
    {
        try {
            $result = $callback();
            $this->lastReadFailed = false;

            return $result;
        } catch (SupplierException $e) {
            // Not a transient API fault, so swallowing it would hide the real
            // problem behind an empty result: "no credentials" and "rate limited"
            // both need the caller to stop and act, not to carry on with nothing.
            throw $e;
        } catch (Throwable $e) {
            $this->lastReadFailed = true;
            $this->logFailure($operation, $e);

            return $fallback;
        }
    }

    /**
     * Whether the last read failed and returned its fallback.
     *
     * Swallowing read failures keeps a supplier being down from taking the whole
     * sync with it, but it makes "could not read" look exactly like "nothing there".
     * For a catalogue walk that is harmless. For invoices it is not: an empty result
     * silently becomes a gap in the books that only surfaces at reconciliation.
     *
     * Same distinction as the three-state order result, for the same reason — the
     * absence of an answer is not the same as an answer of nothing.
     */
    public function lastReadFailed(): bool
    {
        return $this->lastReadFailed;
    }

    protected function logFailure(string $operation, Throwable $e, array $context = []): void
    {
        Log::error(sprintf('[SUPPLIER %s] %s failed: %s', strtoupper($this->key()), $operation, $e->getMessage()), [
            'supplier'  => $this->key(),
            'operation' => $operation,
            'exception' => get_class($e),
        ] + $context);
    }

    /**
     * Build the key that makes a purchase traceable back to its originating order.
     */
    public static function idempotencyKeyFor(string $marketplace, string $orderId): string
    {
        return strtoupper($marketplace).'-'.$orderId;
    }
}
