<?php

namespace App\Services\Suppliers\Connectors;

use App\Services\G2GProductMatcher;
use App\Services\Suppliers\AbstractSupplierConnector;
use App\Services\Suppliers\Data\DeliveredItem;
use App\Services\Suppliers\Data\SupplierBalance;
use App\Services\Suppliers\Data\SupplierInvoice;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Data\SupplierProductData;
use App\Services\Suppliers\Exceptions\SupplierNotConfiguredException;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reloadly — gift cards.
 *
 * First of the five suppliers from the plan, taken first because it is the only
 * one with a proper sandbox: real order flows can be exercised end to end without
 * spending anything.
 *
 * Two things differ from Relograde and are worth knowing:
 *
 *   1. Auth is OAuth2 client-credentials, not a static key. Tokens expire, so one
 *      is fetched and cached rather than requested per call.
 *   2. Every request needs an Accept header naming the API version. Without it
 *      Reloadly answers with a different response shape, which is a confusing way
 *      to discover the header is missing.
 */
class ReloadlyConnector extends AbstractSupplierConnector
{
    /** Reloadly's documented ceiling is higher; this leaves headroom. */
    protected int $requestsPerMinute = 60;

    private const ACCEPT_HEADER = 'application/com.reloadly.giftcards-v1+json';

    public function key(): string
    {
        return 'reloadly';
    }

    public function displayName(): string
    {
        return 'Reloadly';
    }

    public function isConfigured(): bool
    {
        return ! empty($this->config('client_id')) && ! empty($this->config('client_secret'));
    }

    protected function baseUrl(): string
    {
        return rtrim((string) $this->config('base_url', 'https://giftcards-sandbox.reloadly.com'), '/');
    }

    /**
     * Whether this is pointed at the sandbox.
     *
     * Two independent signals exist here -- the explicit `sandbox` config flag
     * and the base URL actually being requested -- and nothing enforces that
     * they agree. Promoting that into a hard fact ("sandbox if EITHER one says
     * so") previously meant a stale flag left over from a config template could
     * keep reporting "sandbox" even after the base URL was pointed at the real
     * host, which is exactly backwards for a label whose job is to warn when
     * real money is at risk.
     *
     * When both signals agree, that is reported with confidence. When they
     * disagree, this is unknown, not guessed at in either direction -- a
     * conflicting answer is worse than no answer, because it would be trusted.
     */
    public function isSandbox(): ?bool
    {
        $flagSaysSandbox = (bool) $this->config('sandbox', true);
        $urlSaysSandbox  = str_contains($this->baseUrl(), 'sandbox');

        return $flagSaysSandbox === $urlSaysSandbox ? $flagSaysSandbox : null;
    }

    protected function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer '.$this->accessToken(),
            'Accept'        => self::ACCEPT_HEADER,
            'Content-Type'  => 'application/json',
        ];
    }

    /**
     * Fetch an access token, reusing a cached one until shortly before it expires.
     *
     * Cached under the client id so switching between sandbox and live credentials
     * cannot hand one environment the other's token.
     */
    public function accessToken(): string
    {
        if (! $this->isConfigured()) {
            throw SupplierNotConfiguredException::for($this->key());
        }

        $cacheKey = 'reloadly-token:'.substr(sha1((string) $this->config('client_id')), 0, 12);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () {
            $response = Http::timeout(30)
                ->asJson()
                ->post((string) $this->config('auth_url', 'https://auth.reloadly.com/oauth/token'), [
                    'client_id'     => $this->config('client_id'),
                    'client_secret' => $this->config('client_secret'),
                    'grant_type'    => 'client_credentials',
                    // Reloadly issues per-product tokens; the audience decides which
                    // API the token is valid for, and it must match the base URL.
                    'audience'      => $this->baseUrl(),
                ]);

            $token = $response->json('access_token');

            if (! $token) {
                throw new \RuntimeException(
                    'Reloadly refused the credentials (HTTP '.$response->status().'). '
                    .'Check the client id and secret, and that the audience matches the environment.'
                );
            }

            return $token;
        });
    }

    /**
     * Walk the gift card catalog.
     *
     * Paged, and yielded rather than collected: the full catalog runs to thousands
     * of products and does not belong in memory at once.
     */
    /** Resumable: flat pagination, and `page` is honoured. */
    public function supportsResume(): bool
    {
        return true;
    }

    /**
     * Walk the gift card catalogue.
     *
     * Reloadly pages from zero and reports `totalPages`, `last` and `totalElements`
     * in the envelope alongside `content`. The job counts pages from one, so the two
     * are converted here rather than leaking a zero-based page into the resume.
     */
    public function getCatalog(array $filters = []): iterable
    {
        // start_page is one-based everywhere else in the system; Reloadly's is not.
        $page = max(0, (int) ($filters['start_page'] ?? 1) - 1);
        $size = (int) ($filters['size'] ?? 200);

        $this->catalogPosition = $page + 1;

        do {
            $query = array_filter([
                'page' => $page,
                'size' => $size,
                // Applied as query parameters so Reloadly does the filtering, per
                // the plan's requirement not to pull everything and filter after.
                'productName'  => $filters['brand'] ?? null,
                'countryCode'  => $filters['country'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            $payload = $this->attempt(
                'getCatalog',
                fn () => $this->readClient()->get('/products', $query)->json(),
                null
            );

            $items = $payload['content'] ?? [];

            if (! is_array($items) || $items === []) {
                break;
            }

            foreach ($items as $item) {
                if (is_array($item)) {
                    yield $this->toProductData($item);
                }
            }

            $page++;
            $this->catalogPosition = $page + 1;
            $isLast = (bool) ($payload['last'] ?? false);
        } while (! $isLast && count($items) === $size);
    }

    public function getProductById(string $supplierSku): ?SupplierProductData
    {
        $item = $this->attempt(
            'getProductById',
            fn () => $this->readClient()->get('/products/'.$supplierSku)->json(),
            null
        );

        if (! is_array($item) || empty($item['productId'])) {
            return null;
        }

        return $this->toProductData($item);
    }

    /**
     * Place a real order.
     *
     * Reloadly supports a caller-supplied identifier, so the originating
     * marketplace order is passed straight through as customIdentifier. That gives
     * a supplier-side record tying their order to ours, which is what makes an
     * indeterminate response reconcilable rather than guesswork.
     */
    public function placeOrder(
        string $supplierSku,
        int $quantity,
        string $idempotencyKey,
        array $context = []
    ): SupplierOrderResult {
        $payload = array_filter([
            'productId'        => is_numeric($supplierSku) ? (int) $supplierSku : $supplierSku,
            'quantity'         => $quantity,
            'unitPrice'        => $context['unit_price'] ?? null,
            'customIdentifier' => $idempotencyKey,
            'senderName'       => $context['sender_name'] ?? 'DigVault',
            'recipientEmail'   => $context['recipient_email'] ?? null,
            'preOrder'         => false,
        ], fn ($v) => $v !== null);

        // Built before the try so the live-order guard, credential check and
        // throttle surface as themselves. Only the send is treated as
        // indeterminate — see the base class.
        $client = $this->orderClient();

        try {
            $response = $client->post('/orders', $payload);
        } catch (Throwable $e) {
            Log::critical('[RELOADLY INDETERMINATE] No confirmed response for '.$idempotencyKey, [
                'error' => $e->getMessage(),
            ]);

            return SupplierOrderResult::unknown($e->getMessage(), ['request' => $payload]);
        }

        $body = $response->json() ?? [];

        if (! $response->successful()) {
            return SupplierOrderResult::failed(
                $body['message'] ?? ('Reloadly returned HTTP '.$response->status()),
                ['request' => $payload, 'response' => $body]
            );
        }

        return SupplierOrderResult::success(
            reference: (string) ($body['transactionId'] ?? $body['customIdentifier'] ?? $idempotencyKey),
            deliveries: self::extractDeliveries($body),
            chargedAmount: isset($body['amount']) ? (float) $body['amount'] : null,
            chargedCurrency: strtoupper((string) ($body['currencyCode'] ?? '')) ?: null,
            raw: ['request' => $payload, 'response' => $body],
        );
    }

    /**
     * Reloadly delivers card codes on a separate endpoint once an order settles, so
     * the order response often carries none. An empty array here means "not yet",
     * not "failed".
     *
     * A card arrives either as a number the buyer types in — with a PIN alongside it,
     * which is part of the delivery and useless without the number — or as a
     * redemption link. Where both are present the number wins, because it is what the
     * buyer actually redeems and the link is a convenience.
     *
     * @return DeliveredItem[]
     */
    public static function extractDeliveries(array $body): array
    {
        $deliveries = [];

        foreach (array_merge($body['smsHistory'] ?? [], $body['cards'] ?? []) as $card) {
            $number = trim((string) ($card['cardNumber'] ?? ''));
            $link   = trim((string) ($card['redemptionUrl'] ?? $card['cardUrl'] ?? ''));

            $value = $number !== '' ? $number : $link;

            if ($value === '') {
                continue;
            }

            $deliveries[] = DeliveredItem::fromSupplier($value, null, array_filter([
                // The PIN is part of the delivery, not metadata about it — a card
                // number without its PIN cannot be redeemed.
                'pin'            => $card['pinCode'] ?? null,
                'expires_at'     => $card['expirationDate'] ?? null,
                // Kept when the number was chosen over it, so the buyer can still
                // be given the shortcut.
                'redemption_url' => ($number !== '' && $link !== '') ? $link : null,
            ], fn ($v) => $v !== null && $v !== ''));
        }

        return $deliveries;
    }

    public function checkBalance(): array
    {
        $body = $this->attempt(
            'checkBalance',
            fn () => $this->readClient()->get('/accounts/balance')->json(),
            null
        );

        if (! is_array($body) || ! isset($body['balance'])) {
            return [];
        }

        return [
            new SupplierBalance(
                // The account's own denomination, which Reloadly states on the
                // balance endpoint. USD is their documented default for an account
                // that has not been set otherwise, not a guess at a missing value.
                currency: strtoupper((string) ($body['currencyCode'] ?? 'USD')),
                amount: (float) $body['balance'],
                // Unknown (conflicting signals) is treated as "do not label this
                // sandbox money" -- never claim a balance is safe test money when
                // it is not actually known to be.
                sandbox: $this->isSandbox() ?? false,
            ),
        ];
    }

    /**
     * Reloadly exposes transactions rather than invoice documents, so invoices are
     * derived from settled orders in the range.
     */
    public function getInvoices(CarbonInterface $from, CarbonInterface $to): array
    {
        $body = $this->attempt(
            'getInvoices',
            fn () => $this->readClient()->get('/reports/transactions', [
                'startDate' => $from->format('Y-m-d H:i:s'),
                'endDate'   => $to->format('Y-m-d H:i:s'),
                'size'      => 200,
            ])->json(),
            null
        );

        $items = $body['content'] ?? [];

        return collect(is_array($items) ? $items : [])
            ->filter(fn ($t) => is_array($t) && ! empty($t['transactionId']))
            ->map(fn ($t) => new SupplierInvoice(
                invoiceId: (string) $t['transactionId'],
                issuedAt: Carbon::parse($t['transactionCreatedTime'] ?? now()),
                amount: (float) ($t['amount'] ?? 0),
                // No stand-in. This figure is converted to NZD for tax reporting,
                // and a guessed currency converts at the wrong rate.
                currency: strtoupper((string) ($t['currencyCode'] ?? '')) ?: null,
                orderReference: $t['customIdentifier'] ?? null,
                raw: $t,
            ))
            ->values()
            ->all();
    }

    /**
     * Convert a Reloadly product into the shared shape.
     *
     * Region comes from the product's country rather than being parsed out of the
     * name, which is more reliable than the text matching the G2G side has to do.
     */
    protected function toProductData(array $item): SupplierProductData
    {
        $matcher = app(G2GProductMatcher::class);

        $name  = (string) ($item['productName'] ?? '');
        $brand = (string) ($item['brand']['brandName'] ?? $name);

        $isGlobal = (bool) ($item['global'] ?? false);
        $country  = strtoupper((string) ($item['country']['isoName'] ?? ''));
        $region   = $isGlobal ? 'GLOBAL' : ($country !== '' ? $matcher->normalizeRegion($country) : null);

        // Reloadly quotes two different numbers, and they are not interchangeable:
        //
        //   recipient denominations — what the customer receives, in their currency
        //   sender denominations    — what we are charged, in our currency
        //
        // A 60 PLN Netflix card has a sender price of 16.12 USD. Reading the
        // recipient figure as the cost would have us paying 60 for a 16 product.
        $senderDenominations    = $item['fixedSenderDenominations'] ?? [];
        $recipientDenominations = $item['fixedRecipientDenominations'] ?? [];

        $senderAmount = is_array($senderDenominations) && $senderDenominations !== []
            ? (float) $senderDenominations[0]
            : ($item['minSenderDenomination'] !== null ? (float) $item['minSenderDenomination'] : null);

        $faceValue = is_array($recipientDenominations) && $recipientDenominations !== []
            ? (float) $recipientDenominations[0]
            : ($item['minRecipientDenomination'] !== null ? (float) $item['minRecipientDenomination'] : null);

        /*
         * A RANGE card is not one price, it is a choice between two — "€25 to
         * €89.99" — and collapsing it to the floor above loses the ceiling
         * entirely. `faceValue` still carries that floor, so nothing that reads it
         * changes; these three add the rest of the range back for anything that
         * wants to show or sell it as one.
         */
        $isRange     = strtoupper((string) ($item['denominationType'] ?? '')) === 'RANGE';
        $faceValueMin = $isRange ? $faceValue : null;
        $faceValueMax = $isRange && $item['maxRecipientDenomination'] !== null
            ? (float) $item['maxRecipientDenomination']
            : null;

        // The reseller discount comes off what we pay; the sender fee goes on top.
        $discountPercent = (float) ($item['discountPercentage'] ?? 0);
        $senderFee       = (float) ($item['senderFee'] ?? 0);

        $cost = $senderAmount !== null
            ? round(($senderAmount * (1 - ($discountPercent / 100))) + $senderFee, 4)
            : 0.0;

        return new SupplierProductData(
            supplierSku: (string) ($item['productId'] ?? ''),
            name: $name,
            costPrice: $cost,
            currency: strtoupper((string) ($item['senderCurrencyCode'] ?? '')) ?: null,
            inStock: true,
            stockQuantity: null,
            // Reloadly's own content category ("Entertainment", "Gaming", ...) rather
            // than a flat "Gift Card" for every product — real signal for classify()
            // and for whatever a product actually is, not a placeholder.
            productType: $this->text($item['category']['name'] ?? null) ?? 'Gift Card',
            region: $region,
            platform: $matcher->detectPlatform($name),
            brand: $matcher->normalizeBrand($brand),
            faceValue: $faceValue,
            faceValueCurrency: strtoupper((string) ($item['recipientCurrencyCode'] ?? '')) ?: null,
            faceValueMin: $faceValueMin,
            faceValueMax: $faceValueMax,
            isSelectableValue: $isRange,
            /*
             * Reloadly sends card artwork on the product and a logo on the brand.
             * The card images are the useful ones for a shop page; the brand logo is
             * the fallback when a product has none of its own.
             */
            imageUrl: $this->firstImage($item),
            gallery: $this->images($item),
            /*
             * The supplier's own redemption steps, per product — "Go to
             * netflix.com/code and enter the code", and so on. `verbose` carries the
             * full text including terms; `concise` is a shorter fallback for the rare
             * item that only sends one. Reloadly never sent a description before this,
             * so the storefront's "About this product" and "How to redeem" sections had
             * nothing of its own to show for every Reloadly product in the catalogue.
             */
            description: $this->text($item['redeemInstruction']['verbose'] ?? $item['redeemInstruction']['concise'] ?? null),
            raw: $item,
        );
    }

    private function text($value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    /** The card artwork, then the brand logo as a fallback. */
    private function firstImage(array $item): ?string
    {
        return $this->images($item)[0] ?? null;
    }

    /**
     * Every image Reloadly offers for a product, deduplicated.
     *
     * The country flag is deliberately left out. It is in the same payload and it is a
     * flag, not the product, so putting it on a card would misrepresent what is being
     * sold.
     */
    private function images(array $item): array
    {
        $urls = array_merge(
            array_values((array) ($item['logoUrls'] ?? [])),
            [(string) ($item['brand']['logoUrl'] ?? '')],
        );

        $urls = array_filter(array_map('trim', $urls), fn ($url) => $url !== '' && str_starts_with($url, 'http'));

        return array_values(array_unique($urls));
    }

    /**
     * Reloadly's token is fetched over plain Http rather than through readClient(),
     * so the version header has to be applied here too.
     */
    protected function readClient(): PendingRequest
    {
        return parent::readClient()->withHeaders(['Accept' => self::ACCEPT_HEADER]);
    }
}
