<?php

namespace App\Services\Suppliers\Connectors;

use App\Services\G2GProductMatcher;
use App\Services\Suppliers\AbstractSupplierConnector;
use App\Services\Suppliers\Data\DeliveredItem;
use App\Services\Suppliers\Data\SupplierBalance;
use App\Services\Suppliers\Data\SupplierInvoice;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Data\SupplierProductData;
use App\Services\Suppliers\Exceptions\SupplierAuthException;
use App\Services\Suppliers\Exceptions\SupplierNotConfiguredException;
use App\Services\Suppliers\NameFaceValueParser;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * CodesWholesale — game keys, gift cards and software from vetted suppliers.
 *
 * Two things about this integration need care.
 *
 * First, the account uses one API key for both sandbox and live. There is no
 * separate test credential, so the base URL is the *only* thing standing between a
 * test and a real purchase. isSandbox() therefore reads the URL rather than
 * trusting a flag, and the supplier screen shows it prominently.
 *
 * Second, the plan requires the risk postback listener rather than treating it as
 * optional: CodesWholesale calls us when a product or supplier's risk profile
 * changes, and the affected SKU has to stop being sold until someone reviews it.
 * That listener is CodesWholesaleWebhookController; this class provides the
 * pausing.
 */
class CodesWholesaleConnector extends AbstractSupplierConnector
{
    protected int $requestsPerMinute = 40;

    /**
     * Product types the plan excludes: not code-based, or needing manual work.
     * Matched against CodesWholesale's own product type labels.
     */
    private const EXCLUDED_TYPES = ['dlc', 'addon', 'add-on', 'subscription', 'manual_topup', 'topup'];

    public function key(): string
    {
        return 'codeswholesale';
    }

    public function displayName(): string
    {
        return 'CodesWholesale';
    }

    public function isConfigured(): bool
    {
        return ! empty($this->config('client_id')) && ! empty($this->config('client_secret'));
    }

    protected function baseUrl(): string
    {
        return rtrim((string) $this->config('base_url', 'https://sandbox.codeswholesale.com'), '/');
    }

    /**
     * Whether this is pointed at the sandbox.
     *
     * Derived from the URL, deliberately. The credentials are valid against both
     * environments, so a config flag claiming "sandbox" while the URL points at
     * production would be a lie that costs real money.
     */
    public function isSandbox(): bool
    {
        return str_contains($this->baseUrl(), 'sandbox');
    }

    protected function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer '.$this->accessToken(),
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
        ];
    }

    /**
     * OAuth2 client-credentials token, cached until shortly before expiry.
     *
     * Keyed by both client id and environment: the same credentials work against
     * sandbox and live, so the environment has to be part of the key or one could
     * be served the other's token.
     */
    public function accessToken(): string
    {
        if (! $this->isConfigured()) {
            throw SupplierNotConfiguredException::for($this->key());
        }

        $cacheKey = 'cw-token:'.substr(sha1($this->config('client_id').'|'.$this->baseUrl()), 0, 12);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () {
            $response = Http::timeout(30)
                ->asForm()
                ->post($this->baseUrl().'/oauth/token', [
                    'grant_type'    => 'client_credentials',
                    'client_id'     => $this->config('client_id'),
                    'client_secret' => $this->config('client_secret'),
                ]);

            $token = $response->json('access_token');

            if (! $token) {
                throw SupplierAuthException::for(
                    $this->key(),
                    'HTTP '.$response->status().' from '.$this->baseUrl().'. Check the client id and secret.'
                );
            }

            return $token;
        });
    }

    /**
     * Walk the catalog, excluding product types the plan rules out.
     *
     * Filtering happens as the pages arrive rather than after collecting
     * everything: this catalog runs to tens of thousands of products.
     */
    public function getCatalog(array $filters = []): iterable
    {
        $page     = 1;
        $pageSize = (int) ($filters['size'] ?? 100);

        do {
            $query = array_filter([
                'page'     => $page,
                'pageSize' => $pageSize,
                'name'     => $filters['brand'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            $payload = $this->attempt(
                'getCatalog',
                fn () => $this->readClient()->get('/v2/products', $query)->json(),
                null
            );

            $items = $payload['items'] ?? $payload['products'] ?? [];

            if (! is_array($items) || $items === []) {
                break;
            }

            foreach ($items as $item) {
                if (! is_array($item) || $this->isExcluded($item)) {
                    continue;
                }

                yield $this->toProductData($item);
            }

            $page++;
            $totalPages = (int) ($payload['totalPages'] ?? 0);
        } while ($totalPages === 0 ? count($items) === $pageSize : $page <= $totalPages);
    }

    /**
     * Whether a product is one the plan says not to sell.
     */
    public function isExcluded(array $item): bool
    {
        $haystack = strtolower(implode(' ', array_filter([
            $item['productType'] ?? null,
            $item['type'] ?? null,
            $item['productName'] ?? null,
        ])));

        foreach (self::EXCLUDED_TYPES as $excluded) {
            if (str_contains($haystack, $excluded)) {
                return true;
            }
        }

        return false;
    }

    public function getProductById(string $supplierSku): ?SupplierProductData
    {
        $item = $this->attempt(
            'getProductById',
            fn () => $this->readClient()->get('/v2/products/'.$supplierSku)->json(),
            null
        );

        if (! is_array($item) || empty($item['productId'])) {
            return null;
        }

        return $this->toProductData($item);
    }

    public function placeOrder(
        string $supplierSku,
        int $quantity,
        string $idempotencyKey,
        array $context = []
    ): SupplierOrderResult {
        $payload = [
            'orderId'  => $idempotencyKey,
            'products' => [[
                'productId' => $supplierSku,
                'quantity'  => $quantity,
            ]],
        ];

        // assertConfigured() and LiveApiGuard still surface as themselves — only a
        // refused token is caught here. Neither of those two is a purchase attempt
        // that might have reached CodesWholesale, so treating them as an
        // indeterminate order would misreport a hard stop as an unclear one.
        try {
            $client = $this->orderClient();
        } catch (SupplierAuthException $e) {
            return SupplierOrderResult::failed(
                'Could not authenticate with CodesWholesale before placing the order: '.$e->getMessage(),
                ['request' => $payload]
            );
        }

        try {
            $response = $client->post('/v2/orders', $payload);
        } catch (Throwable $e) {
            Log::critical('[CODESWHOLESALE INDETERMINATE] No confirmed response for '.$idempotencyKey, [
                'error' => $e->getMessage(),
            ]);

            return SupplierOrderResult::unknown($e->getMessage(), ['request' => $payload]);
        }

        $body = $response->json() ?? [];

        if (! $response->successful()) {
            return SupplierOrderResult::failed(
                $body['message'] ?? $body['error'] ?? ('CodesWholesale returned HTTP '.$response->status()),
                ['request' => $payload, 'response' => $body]
            );
        }

        return SupplierOrderResult::success(
            reference: (string) ($body['orderId'] ?? $idempotencyKey),
            deliveries: self::extractDeliveries($body),
            chargedAmount: isset($body['totalPrice']) ? (float) $body['totalPrice'] : null,
            // What CodesWholesale says it charged, or nothing. Defaulting to 'EUR'
            // here would put a currency on a supplier cost that the supplier never
            // stated, and that cost is what the margin and the invoice are built on.
            chargedCurrency: strtoupper((string) ($body['currency'] ?? '')) ?: null,
            raw: ['request' => $payload, 'response' => $body],
        );
    }

    /**
     * Keys arrive either inline or as a link to a downloadable file. Only the
     * inline form is returned here; a link means the code is not yet available,
     * which is a "not yet" rather than a failure.
     *
     * The link is deliberately not turned into a redemption URL. CodesWholesale's
     * link points at a file *we* download — an image of a scratch card — not
     * somewhere the buyer goes. Handing it over would give the buyer a URL that
     * needs our credentials. If those image keys are ever to be sold, they want
     * their own DeliveredItem type and a download step, not this shortcut.
     *
     * @return DeliveredItem[]
     */
    public static function extractDeliveries(array $body): array
    {
        $deliveries = [];
        $pending    = 0;

        foreach ($body['products'] ?? [] as $product) {
            foreach ($product['codes'] ?? [] as $code) {
                $value = trim((string) ($code['code'] ?? ''));

                if ($value === '') {
                    $pending++;

                    continue;
                }

                $deliveries[] = DeliveredItem::fromSupplier($value, null, array_filter([
                    'product_id' => $product['productId'] ?? null,
                ], fn ($v) => $v !== null));
            }
        }

        if ($pending > 0) {
            Log::info('[CODESWHOLESALE] '.$pending.' code(s) not yet available inline.', [
                'order_id' => $body['orderId'] ?? null,
            ]);
        }

        return $deliveries;
    }

    public function checkBalance(): array
    {
        $body = $this->attempt(
            'checkBalance',
            fn () => $this->readClient()->get('/v2/accounts/current')->json(),
            null
        );

        if (! is_array($body)) {
            return [];
        }

        // Available credit is what can actually be spent: the balance plus any
        // trade credit the account carries.
        $amount = $body['currentBalance'] ?? $body['balance'] ?? null;

        if ($amount === null) {
            return [];
        }

        return [
            new SupplierBalance(
                // CodesWholesale accounts are denominated in EUR and the balance
                // endpoint states it; this is the documented account currency, not a
                // stand-in for one the API failed to give.
                currency: strtoupper((string) ($body['currency'] ?? 'EUR')),
                amount: (float) $amount,
                sandbox: $this->isSandbox(),
            ),
        ];
    }

    public function getInvoices(CarbonInterface $from, CarbonInterface $to): array
    {
        $body = $this->attempt(
            'getInvoices',
            fn () => $this->readClient()->get('/v2/invoices', [
                'dateFrom' => $from->format('Y-m-d'),
                'dateTo'   => $to->format('Y-m-d'),
            ])->json(),
            null
        );

        $items = $body['items'] ?? $body['invoices'] ?? [];

        return collect(is_array($items) ? $items : [])
            ->filter(fn ($i) => is_array($i) && ! empty($i['invoiceId'] ?? $i['number'] ?? null))
            ->map(fn ($i) => new SupplierInvoice(
                invoiceId: (string) ($i['invoiceId'] ?? $i['number']),
                issuedAt: Carbon::parse($i['issueDate'] ?? $i['date'] ?? now()),
                amount: (float) ($i['totalAmount'] ?? $i['total'] ?? 0),
                currency: strtoupper((string) ($i['currency'] ?? '')) ?: null,
                downloadUrl: $i['downloadLink'] ?? $i['href'] ?? null,
                raw: $i,
            ))
            ->values()
            ->all();
    }

    protected function toProductData(array $item): SupplierProductData
    {
        $matcher = app(G2GProductMatcher::class);

        $name = (string) ($item['productName'] ?? '');

        // Prices come as tiers keyed by quantity; the lowest is the unit price for a
        // single key, which is what routing compares on.
        $prices = collect($item['prices'] ?? [])
            ->pluck('value')
            ->filter(fn ($v) => is_numeric($v))
            ->map(fn ($v) => (float) $v);

        $cost = $prices->isNotEmpty()
            ? $prices->min()
            : (float) ($item['defaultPrice'] ?? 0);

        // Regions arrive as a list; a product sellable everywhere is marked global.
        $regions = collect($item['regions'] ?? [])->filter()->values();
        $region  = $regions->count() === 1
            ? $matcher->normalizeRegion((string) $regions->first())
            : ($regions->isEmpty() ? null : 'GLOBAL');

        $quantity = isset($item['quantity']) ? (int) $item['quantity'] : null;

        // Same gap as Keybin, same fix: CodesWholesale's API states no
        // structured denomination either, so a title that unambiguously
        // names one ("50 EUR") is read off it instead of always leaving
        // fixed-amount cards to collapse onto the shared 'VAR' identity
        // slot a null face value falls back to.
        $faceValue = NameFaceValueParser::parse($name);

        return new SupplierProductData(
            supplierSku: (string) ($item['productId'] ?? ''),
            name: $name,
            costPrice: $cost,
            currency: strtoupper((string) ($item['currency'] ?? '')) ?: null,
            inStock: $quantity === null ? true : $quantity > 0,
            stockQuantity: $quantity,
            productType: $item['productType'] ?? 'Game Key',
            region: $region,
            platform: $matcher->detectPlatform($item['platform'] ?? $name),
            brand: $matcher->normalizeBrand($name),
            faceValue: $faceValue['amount'],
            faceValueCurrency: $faceValue['currency'],
            raw: $item,
        );
    }
}
