<?php

namespace App\Services\Suppliers\Connectors;

use App\Services\G2GProductMatcher;
use App\Services\Suppliers\AbstractSupplierConnector;
use App\Services\Suppliers\Data\DeliveredItem;
use App\Services\Suppliers\Data\SupplierBalance;
use App\Services\Suppliers\Data\SupplierInvoice;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Data\SupplierProductData;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Zendit — gift cards, mobile top-ups and eSIM.
 *
 * Three things about this API need care.
 *
 * First, **every monetary value is in minor units**, with the divisor supplied
 * alongside it. A balance of 100000 with a divisor of 100 is $1,000.00, not
 * $100,000.00. Reading the raw figure would overstate every cost by 100x, which is
 * why nothing here touches an amount without dividing it.
 *
 * Second, the catalogue is split by product type rather than served from one
 * endpoint: /vouchers/offers, /topups/offers and /esim/offers. Vouchers are the gift
 * cards, and are what we sell.
 *
 * Third, Zendit **states its own delivery type**, which most suppliers do not. That
 * maps straight onto DeliveredItem rather than needing to be inferred from the
 * value, so a publisher switching from a code to a link is handled by their field
 * changing rather than by us guessing.
 */
class ZenditConnector extends AbstractSupplierConnector
{
    /** Conservative until Zendit's documented ceiling is confirmed. */
    protected int $requestsPerMinute = 60;

    /**
     * Zendit's delivery vocabulary, mapped onto ours.
     *
     * Anything not listed falls through to inference, so a type they add later is
     * handled sensibly instead of being stored as a word nothing can render.
     */
    private const DELIVERY_TYPES = [
        'redemptionURL' => DeliveredItem::TYPE_REDEMPTION_URL,
        'voucher'       => DeliveredItem::TYPE_TEXT_CODE,
        'pin-voucher'   => DeliveredItem::TYPE_TEXT_CODE,
    ];

    public function key(): string
    {
        return 'zendit';
    }

    public function displayName(): string
    {
        return 'Zendit';
    }

    public function isConfigured(): bool
    {
        return ! empty($this->config('api_key'));
    }

    protected function baseUrl(): string
    {
        return rtrim((string) $this->config('base_url', 'https://api.zendit.io/v1'), '/');
    }

    /**
     * Whether this is pointed at the sandbox.
     *
     * Read from the key itself rather than the config flag. Zendit issues separate
     * keys per environment and prefixes the sandbox one with `sand_`, so the key is
     * the only thing that actually decides which wallet gets charged. A config flag
     * claiming "testing" while a production key is set would be a lie that costs
     * real money.
     */
    public function isSandbox(): bool
    {
        return str_starts_with(trim((string) $this->config('api_key')), 'sand_');
    }

    protected function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer '.trim((string) $this->config('api_key')),
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
        ];
    }

    /**
     * Zendit's three product lines, each on its own path.
     *
     * The client's scope covers all three, not just gift cards. They differ only by
     * path, so the same walk and the same mapping serve all of them — but the
     * purchase endpoint differs too, which is why the type has to be remembered
     * rather than inferred at order time.
     */
    private const PRODUCT_LINES = [
        'gift_cards'   => 'vouchers',
        'mobile_topup' => 'topups',
        'esim'         => 'esim',
    ];

    /**
     * Which lines to sync, from config.
     *
     * @return array<string, string> config key => path segment
     */
    private function enabledLines(): array
    {
        $allowed = (array) $this->config('allowed_categories', array_keys(self::PRODUCT_LINES));

        $lines = array_intersect_key(self::PRODUCT_LINES, array_flip($allowed));

        // Never silently sync nothing: an unrecognised config value would otherwise
        // turn the whole supplier off without saying so.
        return $lines !== [] ? $lines : self::PRODUCT_LINES;
    }

    /**
     * Walk the catalogue across every enabled product line.
     *
     * Yielded rather than collected: gift cards alone run to over 6,000 offers and
     * the full set does not belong in memory at once.
     *
     * Zendit requires _limit and _offset on every list call and rejects the request
     * outright without them, so they are always sent.
     */
    /** Resumable, by line and by page. See resumeFilters(). */
    public function supportsResume(): bool
    {
        return true;
    }

    public function getCatalog(array $filters = []): iterable
    {
        $lines = isset($filters['line']) && isset(self::PRODUCT_LINES[$filters['line']])
            ? [$filters['line'] => self::PRODUCT_LINES[$filters['line']]]
            : $this->enabledLines();

        /*
         * Which line to pick up from, not just which page.
         *
         * Zendit is three catalogues behind one connector, and a page number alone
         * cannot say where a walk stopped. Resuming with `start_page` on its own
         * restarted *every* line at that page: it skipped the opening pages of lines
         * it had already finished, re-imported pages of lines it had not reached, and
         * never terminated. The sync log showed it oscillating between page 30 and a
         * slowly climbing number for hours.
         */
        $resumeLine = max(0, (int) ($filters['start_line'] ?? 0));
        $lineIndex  = 0;

        /*
         * Re-keyed with a running index rather than `yield from`.
         *
         * Each inner generator starts its keys at zero, so yielding straight through
         * hands out duplicate keys across the three lines. A foreach does not care,
         * but iterator_to_array() silently keeps only the last item per key — which
         * would quietly drop two thirds of the catalogue for any caller that
         * collects rather than iterates.
         */
        $index = 0;

        foreach ($lines as $path) {
            $current = $lineIndex++;

            // Lines before the resume point were finished by an earlier slice.
            if ($current < $resumeLine) {
                continue;
            }

            $this->catalogLine = $current;

            // Only the line the walk actually stopped in resumes partway through.
            // The ones after it start at the beginning, as they never ran.
            $lineFilters = $current === $resumeLine
                ? $filters
                : ['start_page' => 1] + $filters;

            foreach ($this->walkLine($path, $lineFilters) as $product) {
                yield $index++ => $product;
            }
        }
    }

    /** Which of the three lines the walk is in, so a resume can return to it. */
    protected int $catalogLine = 0;

    /**
     * Everything the next slice needs, not just a page.
     *
     * The sync job carries this straight into the continuation's filters. Connectors
     * with one flat catalogue need only a page; this one needs a line as well.
     *
     * @return array<string, int>
     */
    public function resumeFilters(): array
    {
        return [
            'start_line' => $this->catalogLine,
            'start_page' => $this->catalogPosition(),
        ];
    }

    private function walkLine(string $path, array $filters): iterable
    {
        $limit = (int) ($filters['limit'] ?? 200);

        // Resume where a rate-limited run stopped. Expressed as a page so it reads
        // the same as the other connectors, converted to Zendit's offset here.
        $offset = max(0, ((int) ($filters['start_page'] ?? 1) - 1) * $limit);
        $this->catalogPosition = intdiv($offset, max(1, $limit)) + 1;

        do {
            $query = array_filter([
                '_limit'  => $limit,
                '_offset' => $offset,
                'brand'   => $filters['brand'] ?? null,
                'country' => $filters['country'] ?? null,
                'subType' => $filters['sub_type'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            $payload = $this->attempt(
                'getCatalog:'.$path,
                fn () => $this->readClient()->get('/'.$path.'/offers', $query)->json(),
                null
            );

            $items = $payload['list'] ?? [];

            if (! is_array($items) || $items === []) {
                break;
            }

            foreach ($items as $item) {
                if (is_array($item)) {
                    yield $this->toProductData($item);
                }
            }

            $offset += $limit;
            $this->catalogPosition = intdiv($offset, max(1, $limit)) + 1;
            $total = (int) ($payload['total'] ?? 0);
        } while ($offset < $total);
    }

    /**
     * Look an offer up without knowing which line it belongs to.
     *
     * Each line is tried in turn. Offer ids are unique across Zendit, so the first
     * line that recognises it is the right one.
     */
    public function getProductById(string $supplierSku): ?SupplierProductData
    {
        foreach ($this->enabledLines() as $path) {
            $item = $this->attempt(
                'getProductById:'.$path,
                fn () => $this->readClient()->get('/'.$path.'/offers/'.rawurlencode($supplierSku))->json(),
                null
            );

            if (is_array($item) && ! empty($item['offerId'])) {
                return $this->toProductData($item);
            }
        }

        return null;
    }

    /**
     * Place a real order.
     *
     * Zendit takes a caller-supplied transactionId, so the originating marketplace
     * order goes straight through as the idempotency key. That is worth more here
     * than elsewhere: a repeat of the same transactionId is rejected by Zendit
     * rather than becoming a second purchase, so an indeterminate response can be
     * resolved by reading the transaction back instead of guessing.
     *
     * Note this is the least exercised path in the connector. It cannot be run
     * without spending money, so it is written from the documented contract and
     * guarded rather than proven by a live call.
     */
    public function placeOrder(
        string $supplierSku,
        int $quantity,
        string $idempotencyKey,
        array $context = []
    ): SupplierOrderResult {
        // Built first so the live-order guard, credential check and throttle surface
        // as themselves. Only the send is treated as indeterminate.
        $client = $this->orderClient();

        // Zendit sells one item per transaction. Asking for more and silently
        // delivering one would under-fulfil an order the customer has paid for.
        if ($quantity !== 1) {
            return SupplierOrderResult::failed(
                'Zendit issues one item per transaction, so a quantity of '.$quantity
                .' has to be placed as separate orders.',
                ['request' => ['offerId' => $supplierSku, 'quantity' => $quantity]]
            );
        }

        // Each product line buys on its own path. Posting a top-up to the voucher
        // endpoint is rejected, so the line has to be known rather than assumed —
        // it comes from the product record the catalogue sync wrote.
        $path = $this->purchasePathFor($context);

        $payload = array_filter([
            'transactionId' => $idempotencyKey,
            'offerId'       => $supplierSku,
            'value'         => $this->orderValue($context),
            'recipient'     => $context['recipient'] ?? null,
            'billing'       => $context['billing'] ?? null,
        ], fn ($v) => $v !== null && $v !== []);

        try {
            $response = $client->post('/'.$path.'/purchases', $payload);
        } catch (Throwable $e) {
            Log::critical('[ZENDIT INDETERMINATE] No confirmed response for '.$idempotencyKey, [
                'error' => $e->getMessage(),
            ]);

            return SupplierOrderResult::unknown($e->getMessage(), ['request' => $payload]);
        }

        $body = $response->json() ?? [];

        if (! $response->successful()) {
            return SupplierOrderResult::failed(
                $body['message'] ?? ('Zendit returned HTTP '.$response->status()),
                ['request' => $payload, 'response' => $body]
            );
        }

        // A transaction Zendit has accepted but not finished is not a delivery yet.
        // Reporting it as success with no codes would mark the order fulfilled and
        // leave the customer with nothing.
        $status = strtoupper((string) ($body['status'] ?? ''));

        if (in_array($status, ['PENDING', 'IN_PROGRESS'], true)) {
            return SupplierOrderResult::unknown(
                'Zendit accepted the purchase but has not completed it yet (status '.$status.'). '
                .'Read the transaction back before retrying; the money may already have moved.',
                ['request' => $payload, 'response' => $body]
            );
        }

        return SupplierOrderResult::success(
            reference: (string) ($body['transactionId'] ?? $idempotencyKey),
            deliveries: self::extractDeliveries($body),
            chargedAmount: $this->money($body['cost'] ?? $body['price'] ?? null),
            chargedCurrency: $this->currencyOf($body['cost'] ?? $body['price'] ?? null),
            raw: ['request' => $payload, 'response' => $body],
        );
    }

    /**
     * What the buyer was given.
     *
     * Zendit names its own delivery type, so it is taken rather than inferred. A PIN
     * travels in the meta beside the code, because a pin-voucher cannot be redeemed
     * without both.
     *
     * @return DeliveredItem[]
     */
    public static function extractDeliveries(array $body): array
    {
        $deliveries = [];

        // Delivery sits under the transaction on a completed purchase, but Zendit
        // has also returned it at the top level, so both are read.
        $sources = array_filter([
            $body['redemption'] ?? null,
            $body['delivery'] ?? null,
            $body,
        ], 'is_array');

        foreach ($sources as $source) {
            $value = trim((string) (
                $source['redemptionUrl']
                ?? $source['redemptionURL']
                ?? $source['code']
                ?? $source['voucherCode']
                ?? $source['pin']
                ?? ''
            ));

            if ($value === '') {
                continue;
            }

            $declared = $source['deliveryType'] ?? $body['deliveryType'] ?? null;

            $deliveries[] = DeliveredItem::fromSupplier(
                $value,
                self::DELIVERY_TYPES[$declared] ?? null,
                array_filter([
                    // Part of the delivery, not a note about it: a pin-voucher is
                    // useless without both halves.
                    'pin'        => $source['pin'] ?? null,
                    'expires_at' => $source['expiryDate'] ?? $source['expiresAt'] ?? null,
                    'offer_id'   => $body['offerId'] ?? null,
                ], fn ($v) => $v !== null && $v !== '')
            );

            // The first source that carries a value is the delivery. Reading the
            // rest would duplicate it under a different key.
            break;
        }

        return $deliveries;
    }

    public function checkBalance(): array
    {
        $body = $this->attempt(
            'checkBalance',
            fn () => $this->readClient()->get('/balance')->json(),
            null
        );

        if (! is_array($body) || ! isset($body['availableBalance'])) {
            return [];
        }

        return [
            new SupplierBalance(
                currency: strtoupper((string) ($body['currency'] ?? 'USD')),
                amount: $this->minorToMajor($body['availableBalance'], $body['currencyDivisor'] ?? 100),
                sandbox: $this->isSandbox(),
            ),
        ];
    }

    /**
     * Zendit exposes transactions rather than invoice documents, so invoices are
     * derived from completed transactions in the range -- both debits (stock
     * bought, recorded as a supplier purchase) and credits (our own money
     * moving into the wallet, recorded as a wallet top-up instead). A CREDIT
     * is never counted as a cost: isWalletTopUp tells the caller
     * (SupplierInvoicePuller) which Invoice type to record it as, rather than
     * either silently discarding it (the previous behaviour) or misrecording
     * it as a purchase.
     */
    public function getInvoices(CarbonInterface $from, CarbonInterface $to): array
    {
        $body = $this->attempt(
            'getInvoices',
            fn () => $this->readClient()->get('/transactions', [
                '_limit'  => 200,
                '_offset' => 0,
                'status'  => 'DONE',
            ])->json(),
            null
        );

        $items = $body['list'] ?? [];

        return collect(is_array($items) ? $items : [])
            ->filter(function ($t) use ($from, $to) {
                if (! is_array($t) || empty($t['transactionId']) || empty($t['createdAt'])) {
                    return false;
                }

                return Carbon::parse($t['createdAt'])->betweenIncluded($from, $to);
            })
            ->map(fn ($t) => new SupplierInvoice(
                invoiceId: (string) $t['transactionId'],
                issuedAt: Carbon::parse($t['createdAt']),
                amount: $this->minorToMajor($t['amount'] ?? 0, $t['currencyDivisor'] ?? 100),
                currency: strtoupper((string) ($t['currency'] ?? '')) ?: null,
                orderReference: $t['transactionId'] ?? null,
                raw: $t,
                isWalletTopUp: ($t['type'] ?? null) === 'CREDIT',
            ))
            ->values()
            ->all();
    }

    /**
     * Convert a Zendit offer into the shared shape.
     *
     * `cost` is what we pay and `price` is the face value the customer sees. Reading
     * price as the cost would wipe out the margin on every product, so the two are
     * kept firmly apart.
     */
    protected function toProductData(array $item): SupplierProductData
    {
        $matcher = app(G2GProductMatcher::class);

        $brandName = (string) ($item['brandName'] ?? $item['brand'] ?? '');
        $country   = strtoupper((string) ($item['country'] ?? ''));

        $name = trim($brandName.' '.$this->faceValueLabel($item));

        $brandDetail = $this->brandDetail((string) ($item['brand'] ?? ''));

        return new SupplierProductData(
            supplierSku: (string) ($item['offerId'] ?? ''),
            name: $name !== '' ? $name : (string) ($item['offerId'] ?? ''),
            costPrice: $this->money($item['cost'] ?? null) ?? 0.0,
            currency: $this->currencyOf($item['cost'] ?? null),
            // Zendit publishes an offer as enabled or not; it does not report a
            // count, so there is no quantity to pass on.
            inStock: (bool) ($item['enabled'] ?? false),
            stockQuantity: null,
            productType: $this->productTypeLabel($item),
            region: $country !== '' ? $matcher->normalizeRegion($country) : null,
            platform: $matcher->detectPlatform($name),
            brand: $matcher->normalizeBrand($brandName !== '' ? $brandName : (string) ($item['brand'] ?? '')),
            faceValue: $this->money($this->faceValueBlock($item)),
            faceValueCurrency: $this->currencyOf($this->faceValueBlock($item)),
            /*
             * Artwork and copy come from the brand, not the offer.
             *
             * Zendit's offers endpoint carries no imagery at all, which is why the
             * catalogue had none. Their /brands/{brand} endpoint has brandLogo,
             * brandBigImage, brandGiftImage and a real description, per their API
             * reference. One lookup per brand rather than per offer: twenty-two
             * thousand offers share a few hundred brands.
             */
            imageUrl: $brandDetail['image'] ?? null,
            gallery: $brandDetail['gallery'] ?? [],
            description: $brandDetail['description'] ?? null,
            raw: $item,
        );
    }

    /**
     * A brand's artwork and description, fetched once per brand.
     *
     * Cached because the catalogue walk sees the same brand hundreds of times and a
     * lookup per offer would multiply the request count by an order of magnitude
     * against a supplier we deliberately throttle. A failed lookup caches nothing, so
     * a bad minute does not blank a brand's images for a day.
     *
     * @return array{image: ?string, gallery: array<int, string>, description: ?string}
     */
    private function brandDetail(string $brand): array
    {
        $brand = trim($brand);

        if ($brand === '') {
            return [];
        }

        $cacheKey = 'zendit-brand:'.sha1($this->baseUrl().'|'.$brand);

        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $body = $this->attempt(
            'brandDetail',
            fn () => $this->readClient()->get('/brands/'.rawurlencode($brand))->json(),
            null
        );

        if (! is_array($body)) {
            /*
             * Remember the absence too, or the walk grinds to a halt.
             *
             * Plenty of Zendit's offers name a brand that has no record behind it,
             * and the endpoint answers 404. Caching only successes meant every offer
             * of such a brand cost its own request, and against a ten-a-minute
             * ceiling that is ten products a minute rather than a page at a time:
             * the sync was spending nearly its whole budget on lookups it had
             * already made and already knew would fail.
             *
             * A shorter life than a success, so a brand that gains artwork later is
             * picked up the same day, and a genuinely transient failure costs a few
             * hours of missing images rather than a stalled catalogue.
             */
            Cache::put($cacheKey, [], now()->addHours(6));

            return [];
        }

        $images = array_values(array_unique(array_filter([
            $this->url($body['brandBigImage'] ?? null),
            $this->url($body['brandGiftImage'] ?? null),
            $this->url($body['brandLogo'] ?? null),
        ])));

        $detail = [
            'image'       => $images[0] ?? null,
            'gallery'     => $images,
            'description' => trim((string) ($body['description'] ?? '')) ?: null,
        ];

        Cache::put($cacheKey, $detail, now()->addDays(7));

        return $detail;
    }

    private function url($value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return str_starts_with($value, 'http') ? $value : null;
    }

    /**
     * Which purchase endpoint an order belongs on.
     *
     * Taken from the product record the catalogue sync wrote, not guessed. Buying a
     * mobile top-up through the voucher endpoint is rejected, and defaulting
     * silently to vouchers would turn a top-up order into a failure that looks like
     * a supplier problem rather than our own mistake.
     */
    private function purchasePathFor(array $context): string
    {
        $type = strtolower(trim((string) ($context['product_type'] ?? $context['line'] ?? '')));

        return match (true) {
            str_contains($type, 'top')  => 'topups',
            str_contains($type, 'esim') => 'esim',
            default                     => 'vouchers',
        };
    }

    private function productTypeLabel(array $item): string
    {
        return match (strtoupper((string) ($item['productType'] ?? ''))) {
            'VOUCHER' => 'Gift Card',
            'TOPUP'   => 'Mobile Top-Up',
            'ESIM'    => 'eSIM',
            default   => 'Gift Card',
        };
    }

    private function faceValueLabel(array $item): string
    {
        $value    = $this->money($this->faceValueBlock($item));
        $currency = $this->currencyOf($this->faceValueBlock($item));

        if ($value === null || $currency === null) {
            return '';
        }

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').' '.$currency;
    }

    /**
     * The face value block for an offer.
     *
     * `send` is what the recipient actually receives, which is not always the same
     * as `price` (e.g. a promotional offer sold at face value but delivering a bonus
     * amount) -- confirmed live for ADIDAS_AT_001: send 5.00 EUR vs price 6.50 USD,
     * two different currencies entirely, not just two amounts. This is the current
     * API's field name for it. `sendBenefits` is kept as a second-choice fallback for
     * an older field name of the same concept, in case any offer still carries it
     * instead; `price` remains the last resort for the offers where neither is
     * present, so those do not lose a face value entirely.
     */
    private function faceValueBlock(array $item): ?array
    {
        return $item['send'] ?? $item['sendBenefits'] ?? $item['price'] ?? null;
    }

    /**
     * The purchase amount, for offers that take one.
     *
     * Sent in minor units because that is what Zendit quotes and expects, so it is
     * converted back on the way out rather than left as a decimal they would read as
     * a hundredth of the intended figure.
     */
    private function orderValue(array $context): ?array
    {
        $amount   = $context['amount'] ?? null;
        $currency = $context['currency'] ?? null;

        if ($amount === null || $currency === null) {
            return null;
        }

        $divisor = (int) ($context['currency_divisor'] ?? 100);

        return [
            'currency' => strtoupper((string) $currency),
            'amount'   => (int) round((float) $amount * $divisor),
        ];
    }

    /**
     * A Zendit money block as a decimal.
     *
     * Every amount in this API is an integer in minor units with its divisor beside
     * it. This is the single place that conversion happens.
     */
    private function money(?array $block): ?float
    {
        if (! is_array($block)) {
            return null;
        }

        $amount = $block['fixed'] ?? $block['amount'] ?? $block['min'] ?? null;

        if ($amount === null) {
            return null;
        }

        return $this->minorToMajor($amount, $block['currencyDivisor'] ?? 100);
    }

    private function currencyOf(?array $block): ?string
    {
        if (! is_array($block)) {
            return null;
        }

        return strtoupper((string) ($block['currency'] ?? '')) ?: null;
    }

    /** A divisor of zero would be a division by zero, so it falls back to 1:1. */
    private function minorToMajor($amount, $divisor): float
    {
        $divisor = (int) $divisor;

        return round((float) $amount / ($divisor > 0 ? $divisor : 1), 4);
    }
}
