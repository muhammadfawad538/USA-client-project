<?php

namespace App\Services\Suppliers\Connectors;

use App\Models\Settings;
use App\Services\G2GProductMatcher;
use App\Services\Suppliers\AbstractSupplierConnector;
use App\Services\Suppliers\Data\DeliveredItem;
use App\Services\Suppliers\Data\SupplierBalance;
use App\Services\Suppliers\Data\SupplierInvoice;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Data\SupplierProductData;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Relograde, expressed through the shared supplier contract.
 *
 * Relograde is the one supplier already integrated, so adapting it first proves
 * the contract fits a real API before four more are written against it. The plan
 * names RelogradeService as the structural reference for the others.
 *
 * The older RelogradeService remains in place and still serves the existing
 * webhook path; this sits alongside it as the interface the routing engine and the
 * new sync pipeline will use.
 */
class RelogradeConnector extends AbstractSupplierConnector
{
    /** Conservative until Relograde's documented ceiling is confirmed. */
    protected int $requestsPerMinute = 60;

    public function key(): string
    {
        return 'relograde';
    }

    public function displayName(): string
    {
        return 'Relograde';
    }

    /**
     * Credentials live in the settings table for this supplier, with the config
     * file as fallback — the dashboard writes the former, deployments set the
     * latter, and both are in use.
     */
    public function isConfigured(): bool
    {
        return ! empty($this->apiKey());
    }

    protected function apiKey(): ?string
    {
        $fromSettings = Settings::getSystemSetting('relograde_api_key');

        return $fromSettings ?: config('services.relograde.api_key');
    }

    protected function baseUrl(): string
    {
        $url = Settings::getSystemSetting('relograde_api_url')
            ?: config('services.relograde.url')
            // Confirmed against Relograde's own v1.03 Order Flow docs (Oct
            // 2026): Create/Resolve/Confirm/Cancel are all documented there.
            // If the deployed Settings value still points at 1.02, placeOrder()'s
            // new Resolve call below may hit a host that does not support it --
            // check the live setting if Resolve starts failing outright.
            ?: 'https://connect.relograde.com/api/1.03';

        return rtrim($url, '/');
    }

    protected function authHeaders(): array
    {
        $key = trim((string) $this->apiKey());

        return [
            'Authorization' => str_starts_with($key, 'Bearer ') ? $key : 'Bearer '.$key,
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
        ];
    }

    /**
     * Relograde paginates products per brand, so a full catalog walk is brand by
     * brand. Passing a 'brand' filter narrows it to one, which is what incremental
     * syncs should use.
     *
     * Yields rather than returning an array: the full catalog is far too large to
     * hold in memory at once.
     */
    /** Resumable, by brand and by page. See resumeFilters(). */
    public function supportsResume(): bool
    {
        return true;
    }

    /**
     * Walk every brand's products.
     *
     * Paged with `page`, not `offset`. This is the whole correctness of the walk:
     * Relograde accepts an `offset` parameter and silently ignores it, always
     * answering with page one. Sending `offset` therefore re-read the first hundred
     * products of every brand forever, so any brand with more than a page of stock
     * was both truncated and unable to terminate. Verified against the live API:
     * offset=0, 2 and 4 all return the same two products, while page=1, 2 and 3
     * return different ones.
     */
    public function getCatalog(array $filters = []): iterable
    {
        $brands = isset($filters['brand'])
            ? [$filters['brand']]
            : $this->brandSlugs();

        $pageSize = (int) ($filters['limit'] ?? 100);

        // Where a previous slice stopped: which brand, and how far into it.
        $resumeBrand = max(0, (int) ($filters['start_brand'] ?? 0));
        $brandIndex  = 0;

        foreach ($brands as $brandSlug) {
            $current = $brandIndex++;

            // Brands before the resume point were finished by an earlier slice.
            if ($current < $resumeBrand) {
                continue;
            }

            $this->catalogBrand = $current;

            // Only the brand the walk stopped inside resumes partway through.
            $page = $current === $resumeBrand
                ? max(1, (int) ($filters['start_page'] ?? 1))
                : 1;

            do {
                $this->catalogPosition = $page;

                $response = $this->attempt(
                    'getCatalog',
                    fn () => $this->readClient()->get('/product', [
                        'brandSlug' => $brandSlug,
                        'limit'     => $pageSize,
                        'page'      => $page,
                    ])->json(),
                    null
                );

                $items = $response['data'] ?? [];

                if (! is_array($items) || $items === []) {
                    break;
                }

                foreach ($items as $item) {
                    if (is_array($item)) {
                        yield $this->toProductData($item);
                    }
                }

                // Their own count of pages, rather than inferring from a full page.
                // A brand whose total is an exact multiple of the page size would
                // otherwise cost one wasted request per brand.
                $pages = (int) ($response['pagination']['pages'] ?? 0);
                $page++;
            } while ($pages > 0 ? $page <= $pages : count($items) === $pageSize);

            // Finished this brand, so a resume starts cleanly at the next one.
            $this->catalogPosition = 1;
        }
    }

    /** Which brand the walk is in, so a resume can return to it. */
    protected int $catalogBrand = 0;

    /**
     * Everything the next slice needs, not just a page.
     *
     * @return array<string, int>
     */
    public function resumeFilters(): array
    {
        return [
            'start_brand' => $this->catalogBrand,
            'start_page'  => $this->catalogPosition(),
        ];
    }

    /** @return array<int, string> */
    protected function brandSlugs(): array
    {
        $response = $this->attempt(
            'getBrands',
            fn () => $this->readClient()->get('/brand')->json(),
            []
        );

        $brands = $response['data'] ?? $response ?? [];

        return collect(is_array($brands) ? $brands : [])
            ->pluck('slug')
            ->filter()
            ->values()
            ->all();
    }

    public function getProductById(string $supplierSku): ?SupplierProductData
    {
        $response = $this->attempt(
            'getProductById',
            fn () => $this->readClient()->get('/product', ['slug' => $supplierSku])->json(),
            null
        );

        $items = $response['data'] ?? $response ?? [];
        $item  = is_array($items) ? ($items[0] ?? $items) : null;

        if (! is_array($item) || empty($item['slug'])) {
            return null;
        }

        return $this->toProductData($item);
    }

    /**
     * Place a real order.
     *
     * Confirmed directly from Relograde's own v1.03 Order Flow docs and
     * support (Oct 2026), after the client reported orders stuck "held" with
     * an expired G2G delivery window: placing an order is two separate API
     * calls, not one. POST /order ("Create") only checks availability and
     * locks pricing -- it does not charge the balance, and nothing confirms
     * the stored cost breakdown there is the final one. Nothing before this
     * fix ever called the second step, so every Relograde purchase sat
     * created-but-unconfirmed until someone manually confirmed it by hand on
     * Relograde's own site -- exactly the client's own diagnosis.
     *
     * PATCH /order/resolve/{trx} is used for that second step, not
     * /order/confirm/{trx}: Resolve is documented as "real-time delivery" for
     * exactly one order, which is what an instant marketplace fulfilment
     * needs; Confirm explicitly supports an asynchronous `pending` result
     * that would need polling GET /order/{trx} or a webhook receiver this
     * codebase does not have. Resolve auto-cancels after 20-30 seconds if it
     * cannot complete -- confirmed from the docs, not assumed -- which this
     * treats the same conservative way as every other ambiguous outcome
     * below: `unknown`, never a clean `failed`, because a real order already
     * exists at Relograde by the time Resolve is even reached.
     *
     * orderClient() enforces both the live-order guard and the no-retry rule. A
     * thrown exception here means no confirmed answer, which is reported as
     * unknown rather than failed — the difference decides whether a human has to
     * reconcile before anything is retried.
     */
    public function placeOrder(
        string $supplierSku,
        int $quantity,
        string $idempotencyKey,
        array $context = []
    ): SupplierOrderResult {
        $currency = strtolower(trim((string) ($context['currency'] ?? '')));

        // Built outside the try on purpose. This is where the live-order guard, the
        // credential check and the throttle run, and all three mean the request was
        // never sent. Catching them here would report "unknown" — which claims money
        // may have moved and demands a human reconciliation — for a call that
        // provably never left the machine. Those propagate; only the send is caught.
        //
        // It also comes before the currency check below, so the kill switch is the
        // first thing every purchase meets and no other refusal can mask it.
        $client = $this->orderClient();

        // No currency, no purchase.
        //
        // This defaulted to 'eur', so an order whose currency was never established
        // was still bought — in euros, whatever the sale was actually in. Refusing
        // is reported as `failed` rather than `unknown` because nothing has been
        // sent yet, so no money can have moved and a caller may safely retry once
        // the currency is known.
        if (strlen($currency) !== 3 || ! ctype_alpha($currency)) {
            return SupplierOrderResult::failed(
                'No currency was given for this order, so it cannot be purchased. '
                .'Buying in an assumed currency spends real money on a guess.',
                ['request' => ['productSlug' => $supplierSku, 'reference' => $idempotencyKey]]
            );
        }

        $payload = [
            'items'           => [['amount' => $quantity, 'productSlug' => $supplierSku]],
            'reference'       => $idempotencyKey,
            // Always the EUR wallet, whatever the sale or the product is quoted in:
            // Relograde converts on its own side (client instruction). The sale
            // currency above is only checked to be known, not used to pay.
            'paymentCurrency' => 'eur',
        ];

        try {
            $response = $client->post('/order', $payload);
        } catch (Throwable $e) {
            Log::critical('[RELOGRADE INDETERMINATE] No confirmed response for '.$idempotencyKey, [
                'error' => $e->getMessage(),
            ]);

            return SupplierOrderResult::unknown($e->getMessage(), ['request' => $payload]);
        }

        $body = $response->json() ?? [];

        if (! $response->successful()) {
            return SupplierOrderResult::failed(
                $body['message'] ?? ('Relograde returned HTTP '.$response->status()),
                ['request' => $payload, 'response' => $body]
            );
        }

        // Create locks pricing; it does not charge anything and (unconfirmed
        // either way by the docs) is not assumed to carry real delivery codes
        // -- see extractDeliveries() below, which only ever runs against
        // Resolve's own response now, never Create's.
        $trx = $body['trx'] ?? null;

        if (! is_string($trx) || $trx === '') {
            // A real order may already exist at Relograde with no way to name
            // it back -- never assumed closed, never retried blind.
            Log::critical('[RELOGRADE INDETERMINATE] Create succeeded with no trx for '.$idempotencyKey, [
                'response' => $body,
            ]);

            return SupplierOrderResult::unknown(
                'Relograde created the order but returned no trx id, so it could not be resolved.',
                ['request' => $payload, 'response' => $body]
            );
        }

        try {
            $resolveResponse = $client->patch('/order/resolve/'.$trx);
        } catch (Throwable $e) {
            // The order genuinely exists at Relograde by this point (trx is
            // real) -- a network fault or timeout here means its true state
            // is unknown, same as a Create-call exception. Never assumed to
            // have expired or cancelled itself; see this method's own
            // docblock.
            Log::critical('[RELOGRADE INDETERMINATE] No confirmed resolve response for '.$idempotencyKey.' (trx '.$trx.')', [
                'error' => $e->getMessage(),
            ]);

            return SupplierOrderResult::unknown(
                'Order '.$trx.' was created but could not be resolved: '.$e->getMessage(),
                ['request' => $payload, 'create_response' => $body]
            );
        }

        $resolveBody = $resolveResponse->json() ?? [];

        if (! $resolveResponse->successful()) {
            // Conservative on purpose: a non-2xx here is not treated as a
            // clean refusal (unlike Create's own currency check above, which
            // runs before anything is sent). Resolve's actual failure/
            // auto-cancel response shape has not been confirmed, and Create
            // already locked pricing against a real order -- so whether
            // anything was charged is genuinely unknown, not "safely nothing
            // happened."
            Log::critical('[RELOGRADE INDETERMINATE] Resolve refused for '.$idempotencyKey.' (trx '.$trx.')', [
                'status'   => $resolveResponse->status(),
                'response' => $resolveBody,
            ]);

            return SupplierOrderResult::unknown(
                'Order '.$trx.' was created but Relograde refused to resolve it (HTTP '.$resolveResponse->status().'): '
                .($resolveBody['message'] ?? 'no reason given').'.',
                ['request' => $payload, 'create_response' => $body, 'resolve_response' => $resolveBody]
            );
        }

        $deliveries = self::extractDeliveries($resolveBody);

        // The order is paid for. If Resolve's reply carried no codes (or in a shape we
        // do not read), ask Relograde for the finished order before concluding there
        // is nothing to deliver -- reporting a quantity mismatch for an order we paid
        // for is exactly how a purchase ended up with no code. Read-only.
        if ($deliveries === []) {
            $fetched = $this->attempt(
                'getOrder',
                fn () => $this->readClient()->get('/order/'.$trx)->json(),
                null
            );

            if (is_array($fetched)) {
                $deliveries = self::extractDeliveries($fetched['data'] ?? $fetched);
            }
        }

        return SupplierOrderResult::success(
            reference: $resolveBody['trx'] ?? $trx,
            deliveries: $deliveries,
            chargedAmount: isset($resolveBody['totalPrice']) ? (float) $resolveBody['totalPrice'] : (isset($body['totalPrice']) ? (float) $body['totalPrice'] : null),
            chargedCurrency: 'EUR',
            raw: ['request' => $payload, 'create_response' => $body, 'resolve_response' => $resolveBody],
        );
    }

    /**
     * Deliveries are returned to the caller but never logged.
     *
     * Relograde returns a code either as a bare string or as an object which may
     * carry its own type and a redemption link. Where it states a type we take it;
     * where it does not, the value is typed by inference, so a switch from keys to
     * links on their side needs no change here.
     *
     * @return DeliveredItem[]
     */
    public static function extractDeliveries(array $body): array
    {
        $deliveries = [];

        foreach ($body['items'] ?? [] as $item) {
            // Relograde's order response lists delivered codes under orderLines
            // (the same shape the order importers already read), as voucherCode.
            foreach ($item['orderLines'] ?? [] as $line) {
                if (! is_array($line)) {
                    continue;
                }

                // Only the voucher code. A line's `token` is the end of the buyer's
                // reward link, not a code: sending it gave a buyer a string that
                // redeems nothing. With no voucherCode yet, the caller's read-only
                // GET /order/{trx} fetches it, and failing that the order is held.
                $value = trim((string) ($line['voucherCode'] ?? ''));

                if ($value === '') {
                    continue;
                }

                $deliveries[] = DeliveredItem::fromSupplier(
                    $value,
                    null,
                    array_filter([
                        'serial'     => $line['voucherSerial'] ?? null,
                        'expires_at' => $line['voucherDateExpired'] ?? null,
                        'product_id' => $item['productId'] ?? $item['product_id'] ?? null,
                    ], fn ($v) => $v !== null)
                );
            }

            foreach ($item['codes'] ?? [] as $code) {
                if (! is_array($code)) {
                    $value = trim((string) $code);

                    if ($value !== '') {
                        $deliveries[] = DeliveredItem::fromSupplier($value);
                    }

                    continue;
                }

                // A link is the delivery when there is no code beside it.
                $value = trim((string) ($code['code'] ?? $code['url'] ?? $code['link'] ?? ''));

                if ($value === '') {
                    continue;
                }

                $deliveries[] = DeliveredItem::fromSupplier(
                    $value,
                    $code['type'] ?? $code['delivery_type'] ?? null,
                    array_filter([
                        'pin'        => $code['pin'] ?? null,
                        'expires_at' => $code['expiry'] ?? $code['expires_at'] ?? null,
                        'product_id' => $item['productId'] ?? $item['product_id'] ?? null,
                    ], fn ($v) => $v !== null)
                );
            }
        }

        return $deliveries;
    }

    public function checkBalance(): array
    {
        $response = $this->attempt(
            'checkBalance',
            fn () => $this->readClient()->get('/account')->json(),
            []
        );

        $balances = $response['data'] ?? $response ?? [];

        return collect(is_array($balances) ? $balances : [])
            ->filter(fn ($b) => is_array($b) && isset($b['currency']))
            ->map(fn ($b) => new SupplierBalance(
                currency: strtoupper($b['currency']),
                amount: (float) ($b['totalAmount'] ?? 0),
                sandbox: ($b['state'] ?? null) === 'sandbox',
            ))
            ->values()
            ->all();
    }

    /**
     * Relograde exposes orders rather than a dedicated invoice endpoint, so
     * invoices are derived from orders in the range.
     */
    public function getInvoices(CarbonInterface $from, CarbonInterface $to): array
    {
        $response = $this->attempt(
            'getInvoices',
            fn () => $this->readClient()->get('/order')->json(),
            []
        );

        $orders = $response['data'] ?? $response ?? [];

        return collect(is_array($orders) ? $orders : [])
            ->filter(function ($order) use ($from, $to) {
                if (! is_array($order) || empty($order['createdAt'])) {
                    return false;
                }

                $created = Carbon::parse($order['createdAt']);

                return $created->betweenIncluded($from, $to);
            })
            ->map(fn ($order) => new SupplierInvoice(
                invoiceId: (string) ($order['trx'] ?? $order['id'] ?? ''),
                issuedAt: Carbon::parse($order['createdAt']),
                amount: (float) ($order['totalPrice'] ?? 0),
                currency: strtoupper((string) ($order['paymentCurrency'] ?? '')) ?: null,
                orderReference: $order['reference'] ?? null,
                raw: $order,
            ))
            ->values()
            ->all();
    }

    /**
     * Convert a Relograde product into the shared shape.
     *
     * Region and platform are parsed out of the product name with the same matcher
     * the G2G side uses, so both catalogs end up with identical canonical codes and
     * can be compared directly.
     */
    protected function toProductData(array $item): SupplierProductData
    {
        $matcher = app(G2GProductMatcher::class);
        $name    = (string) ($item['name'] ?? $item['slug'] ?? '');

        $region = null;
        foreach (array_reverse(preg_split('/\s+/', trim($name)) ?: []) as $token) {
            $clean = strtoupper(preg_replace('/[^A-Za-z]/', '', $token) ?? '');
            if ($clean !== '' && strlen($clean) <= 2) {
                $region = $matcher->normalizeRegion($clean);
                break;
            }
        }

        return new SupplierProductData(
            supplierSku: (string) ($item['slug'] ?? ''),
            name: $name,
            costPrice: (float) ($item['priceAmount'] ?? $item['priceAmountInPaymentCurrency'] ?? 0),
            currency: strtoupper((string) ($item['priceCurrency'] ?? $item['paymentCurrency'] ?? '')) ?: null,
            inStock: (bool) ($item['isStocked'] ?? false),
            productType: $item['category'] ?? null,
            region: $region,
            platform: $matcher->detectPlatform($name),
            brand: $matcher->normalizeBrand((string) ($item['brandSlug'] ?? $item['brandName'] ?? '')),
            faceValue: isset($item['faceValueAmount']) ? (float) $item['faceValueAmount'] : null,
            faceValueCurrency: isset($item['faceValueCurrency']) ? strtoupper($item['faceValueCurrency']) : null,
            raw: $item,
        );
    }
}
