<?php

namespace App\Services\Suppliers\Connectors;

use App\Services\Catalog\Regions;
use App\Services\G2GProductMatcher;
use App\Services\Suppliers\AbstractSupplierConnector;
use App\Services\Suppliers\Data\DeliveredItem;
use App\Services\Suppliers\Data\SupplierBalance;
use App\Services\Suppliers\Data\SupplierInvoice;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Data\SupplierProductData;
use App\Services\Suppliers\NameFaceValueParser;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keybin — a B2B marketplace of game keys and software, sold by many merchants.
 *
 * Different in shape from the other suppliers: a Keybin product is not something we
 * buy, it is a title with a list of *merchant listings* underneath it, each with its
 * own price, stock and seller. Choosing well is the integration.
 *
 * The client's quality rules, and why each one matters:
 *
 *   - merchants rated 4.5 and above only, to keep out sellers who supply bad keys
 *   - active listings with real stock, since a declared count is not a promise
 *   - one listing per product, so the same title from six merchants is one row
 *   - instant delivery only; pre-orders and manual fulfilment belong to the
 *     storefront, not to marketplace listings a customer expects immediately
 *
 * Two practical notes. Auth is a `PERSONAL-TOKEN` header rather than a bearer
 * token, which is what made every early request look like an IP problem. And
 * Cloudflare sits in front of the API and rate-limits bursts aggressively, so this
 * connector is deliberately gentler than the others.
 */
class KeybinConnector extends AbstractSupplierConnector
{
    /**
     * Well below the others. Keybin's edge starts refusing bursts long before any
     * documented API limit, and a refusal there looks like an outage rather than
     * back-pressure.
     */
    protected int $requestsPerMinute = 20;

    /** Keybin rejects anything larger with a 400. */
    private const MAX_PAGE_SIZE = 50;

    public function key(): string
    {
        return 'keybin';
    }

    public function displayName(): string
    {
        return 'Keybin';
    }

    public function isConfigured(): bool
    {
        return ! empty($this->config('api_key'));
    }

    protected function baseUrl(): string
    {
        return rtrim((string) $this->config('base_url', 'https://api.keybin.net'), '/');
    }

    protected function authHeaders(): array
    {
        return [
            'PERSONAL-TOKEN' => trim((string) $this->config('api_key')),
            'Accept'         => 'application/json',
            'Content-Type'   => 'application/json',
        ];
    }

    /**
     * Keybin's edge rejects requests without a browser-ish user agent, and answers
     * a bare client with a Cloudflare challenge page rather than JSON.
     */
    protected function readClient(): PendingRequest
    {
        return parent::readClient()->withHeaders(['User-Agent' => 'DigVault/1.0 (+https://digvault.net)']);
    }

    protected function orderClient(): PendingRequest
    {
        return parent::orderClient()->withHeaders(['User-Agent' => 'DigVault/1.0 (+https://digvault.net)']);
    }

    // ------------------------------------------------------------- quality

    private function minMerchantRating(): float
    {
        return (float) $this->config('min_merchant_rating', 4.5);
    }

    private function minMerchantOrders(): int
    {
        return (int) $this->config('min_merchant_orders', 100);
    }

    /**
     * Whether a merchant listing is one we are willing to resell.
     *
     * Rating alone is not enough: a five-star merchant with four completed orders
     * has not been tested by anything. The bad-key and refund figures are the ones
     * that actually predict a customer complaint, so they are used where present.
     */
    public function listingQualifies(array $listing): bool
    {
        if (! ($listing['isActive'] ?? false)) {
            return false;
        }

        // A declared count is what the merchant says they have. Active stock is what
        // Keybin can actually deliver, and only the second one fulfils an order.
        if ((int) ($listing['activeStock'] ?? 0) < 1) {
            return false;
        }

        // Null means Keybin has not confirmed the merchant can deliver right now.
        if (($listing['canDeliver'] ?? null) === false) {
            return false;
        }

        $rating = $listing['merchant']['rating'] ?? [];

        if ((float) ($rating['rating'] ?? 0) < $this->minMerchantRating()) {
            return false;
        }

        if ((int) ($rating['numberOfOrders'] ?? 0) < $this->minMerchantOrders()) {
            return false;
        }

        // Present as a percentage. A merchant shipping dead keys is exactly what the
        // rating filter is meant to exclude, and this says it directly.
        if ((float) ($rating['badKeysPercentage'] ?? 0) > (float) $this->config('max_bad_keys_percent', 2)) {
            return false;
        }

        return true;
    }

    /**
     * Whether the product itself is one we sell.
     *
     * Unreleased titles are no longer dropped here.
     *
     * They were, and for the right reason: a marketplace buyer expects a key
     * immediately and would open a dispute. But the client wants pre-orders on the
     * storefront, so throwing them away at import made that impossible. They are
     * imported and flagged instead — `SyncProductToG2GJob` refuses to list a
     * pre-order, which keeps the marketplaces exactly as they were.
     */
    public function productQualifies(array $product): bool
    {
        $type = strtolower((string) ($product['type'] ?? 'key'));

        /*
         * Configurable rather than hardcoded, per config('services.keybin.
         * allowed_product_types') — that setting existed already but was never
         * actually read here, which meant it could be edited with no effect. The
         * default keeps every type this connector has ever actually seen qualify
         * ('key', 'giftcard', 'gift_card') plus the two the config previously
         * declared alone ('cd_key', 'pin'), so widening the config cannot narrow
         * what already imports.
         */
        return in_array($type, $this->config('allowed_product_types', ['key', 'giftcard', 'gift_card']), true);
    }

    /**
     * The single listing to sell a product from.
     *
     * One per product, so the same title offered by six merchants becomes one row
     * rather than six near-identical ones competing with each other. Cheapest among
     * those that qualify, since they have already passed the quality bar and price
     * is what is left to choose on.
     */
    public function bestListing(array $product): ?array
    {
        $qualifying = array_filter(
            $product['listings'] ?? [],
            fn ($l) => is_array($l) && $this->listingQualifies($l)
        );

        if ($qualifying === []) {
            return null;
        }

        usort($qualifying, fn ($a, $b) => $this->listingPrice($a) <=> $this->listingPrice($b));

        return $qualifying[0];
    }

    /**
     * What we would actually pay.
     *
     * `tierPrice` is our negotiated rate where Keybin gives one; `price` is the
     * headline. Taking the headline when a tier exists would overstate every cost
     * and quietly shrink the margin on the whole catalogue.
     */
    private function listingPrice(array $listing): float
    {
        $price = $listing['price'] ?? [];

        foreach (['tierPrice', 'price'] as $field) {
            if (isset($price[$field]) && (float) $price[$field] > 0) {
                return (float) $price[$field];
            }
        }

        return 0.0;
    }

    // ------------------------------------------------------------ catalogue

    /**
     * Walk the catalogue, keeping only what passes the quality rules.
     *
     * Yielded rather than collected: Keybin runs to tens of thousands of products
     * and the full set does not belong in memory at once.
     */
    /** Pages are numbered and `start_page` is honoured, so a walk can be resumed. */
    public function supportsResume(): bool
    {
        return true;
    }

    public function getCatalog(array $filters = []): iterable
    {
        // Resume where a rate-limited run stopped, rather than starting over.
        $page = max(1, (int) ($filters['start_page'] ?? 1));
        $this->catalogPosition = $page;

        /*
         * Keybin refuses a page larger than fifty outright, with
         * "take must not be greater than 50" and a 400. Capping here rather than
         * trusting the caller means a filter asking for more quietly gets the
         * largest page allowed instead of failing the whole sync — which is exactly
         * what happened the first time this ran with a default of a hundred.
         */
        $take = max(1, min(self::MAX_PAGE_SIZE, (int) ($filters['limit'] ?? self::MAX_PAGE_SIZE)));

        do {
            $query = array_filter([
                'page'           => $page,
                'take'           => $take,
                'embed_listings' => 'true',
                'onlyAvailable'  => 'true',
                'keywords'       => $filters['brand'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            $payload = $this->attempt(
                'getCatalog',
                fn () => $this->readClient()->get('/v1/products', $query)->json(),
                null
            );

            $items = $payload['data'] ?? [];

            if (! is_array($items) || $items === []) {
                break;
            }

            foreach ($items as $item) {
                if (! is_array($item) || ! $this->productQualifies($item)) {
                    continue;
                }

                $listing = $this->bestListing($item);

                if ($listing === null) {
                    continue;
                }

                /*
                 * One unreadable product must not end the walk.
                 *
                 * The job already guards the write, but not the read, and everything
                 * here is shaped by whatever the supplier sent. A single product with
                 * an unexpected field threw out of this generator and took the whole
                 * catalogue with it: the run stopped at that product and every one
                 * after it was simply never imported, with a sync log that said
                 * "failed" and nothing about how far it had got.
                 */
                try {
                    $product = $this->toProductData($item, $listing);
                } catch (\Throwable $e) {
                    Log::warning('[KEYBIN] Skipped a product that could not be read.', [
                        'product_id' => $item['id'] ?? null,
                        'name'       => $item['name'] ?? null,
                        'error'      => $e->getMessage(),
                    ]);

                    continue;
                }

                yield $product;
            }

            $total = (int) ($payload['total'] ?? 0);
            $page++;

            // Recorded before the next request, so a throttle refusal leaves the
            // position pointing at the page that still needs fetching.
            $this->catalogPosition = $page;
        } while (($page - 1) * $take < $total);
    }

    public function getProductById(string $supplierSku): ?SupplierProductData
    {
        // The sku is the listing id; the product carries it. Keybin looks up by
        // product, so the caller stores both.
        $item = $this->attempt(
            'getProductById',
            fn () => $this->readClient()->get('/v1/products/'.rawurlencode($supplierSku), ['embed_listings' => 'true'])->json(),
            null
        );

        if (! is_array($item) || empty($item['id'])) {
            return null;
        }

        $listing = $this->bestListing($item);

        return $listing === null ? null : $this->toProductData($item, $listing);
    }

    protected function toProductData(array $item, array $listing): SupplierProductData
    {
        $matcher = app(G2GProductMatcher::class);
        $name    = (string) ($item['name'] ?? '');

        /*
         * Keybin's API states no structured denomination at all -- read off
         * the title text instead, and only when it unambiguously states one.
         * Without this, every fixed-amount card of the same brand/region
         * shares the literal 'VAR' identity slot Product::keyFor() falls
         * back to for a null face value, merging genuinely different
         * denominations onto one product row (confirmed live: Keybin's own
         * "Steam Gift Card 50 USD" merged three offers costing 9.52 / 44.15
         * / 47.10 EUR -- three different real cards). A title with no clear
         * amount ("DOOM Steam Key GLOBAL") still parses to null, same as
         * before -- nothing here is specific to Keybin's naming beyond
         * reading the same title field it always sent.
         */
        $faceValue = NameFaceValueParser::parse($name);

        return new SupplierProductData(
            // The listing is what gets bought, so the listing id is the sku.
            supplierSku: (string) ($listing['id'] ?? ''),
            name: $name,
            costPrice: $this->listingPrice($listing),
            currency: strtoupper((string) ($listing['price']['currency'] ?? '')) ?: null,
            inStock: (int) ($listing['activeStock'] ?? 0) > 0,
            stockQuantity: (int) ($listing['activeStock'] ?? 0),
            productType: 'Game Key',
            region: $this->region($item, $name),
            platform: (string) ($item['platform']['name'] ?? '') ?: $matcher->detectPlatform($name),
            brand: $matcher->normalizeBrand((string) ($item['publisher'] ?? $item['developer'] ?? '')),
            faceValue: $faceValue['amount'],
            faceValueCurrency: $faceValue['currency'],
            /*
             * Everything the storefront needs for a product page, from Keybin's own
             * spec (Open API 1.5.5, ProductWithListingDto). All of this was being
             * thrown away at import, which is why every shop page was text on a card.
             */
            imageUrl: $this->text($item['image'] ?? null),
            gallery: $this->gallery($item),
            videoUrl: $this->text($item['video'] ?? null),
            description: $this->text($item['description'] ?? null),
            requirements: $this->requirements($item['requirements'] ?? null),
            restrictions: $this->restrictions($item),
            publisher: $this->text($item['publisher'] ?? $item['developer'] ?? null),
            releaseDate: $this->text($item['releaseDate'] ?? null),
            isPreorder: ($item['isReleased'] ?? true) === false,
            raw: [
                'product_id' => $item['id'] ?? null,
                'listing'    => $listing,
                'merchant'   => $listing['merchant'] ?? null,
            ],
        );
    }

    /**
     * Where a product can actually be redeemed.
     *
     * Keybin's `region.code` says GLOBAL or ROW for products its own title says are
     * locked to one country: "Intersport Gift Card 20 EUR - Intersport Key -
     * SLOVENIA" arrives as ROW. Taking the field at face value put a Worldwide badge
     * on region-locked cards, which is the one thing the badge exists to prevent.
     *
     * The title is only consulted when the supplier claims worldwide. A stated
     * country is never overridden by one read out of a name, because the field is
     * the better source whenever it says anything specific.
     */
    private function region(array $item, string $name): ?string
    {
        /*
         * Normalised here rather than left as the matcher returns it. Keybin writes
         * "turkey" where the others write "TR", and storing both spellings splits one
         * country into two entries in the storefront's region filter.
         */
        $stated = Regions::normalise(
            app(G2GProductMatcher::class)->normalizeRegion((string) ($item['region']['code'] ?? '')) ?: null
        );

        if ($stated !== null && ! Regions::isWorldwide($stated)) {
            return $stated;
        }

        $fromTitle = Regions::fromLabel($name);

        return ($fromTitle !== null && ! Regions::isWorldwide($fromTitle))
            ? $fromTitle
            : $stated;
    }

    /**
     * The further images, without repeating the cover.
     *
     * Keybin numbers them image, image2, image3 rather than sending an array, and
     * sometimes repeats the same URL across them.
     */
    private function gallery(array $item): array
    {
        $images = array_filter([
            $this->text($item['image'] ?? null),
            $this->text($item['image2'] ?? null),
            $this->text($item['image3'] ?? null),
        ]);

        return array_values(array_unique($images));
    }

    /** An array of strings as one block of text, or null if there is nothing in it. */
    private function joinLines($value): ?string
    {
        $lines = array_filter(
            array_map(fn ($line) => is_string($line) ? trim($line) : '', (array) $value),
            fn ($line) => $line !== ''
        );

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * System requirements, which Keybin sends as a nested object rather than lines.
     *
     * `{minimal: {reqprocessor, reqgraphics, ...}, recommended: {...}}`, and treating
     * it as a list of strings was throwing a TypeError out of the generator. That
     * aborted the entire walk, which is why all 7,424 game keys had no description
     * or artwork: not a slow import, a crash on the first product carrying a spec.
     *
     * Most products send the object with every field blank, so an empty tier is
     * dropped rather than printed as a heading with nothing under it.
     */
    private function requirements($value): ?string
    {
        if (! is_array($value)) {
            return $this->joinLines($value);
        }

        $labels = [
            'reqsystem'    => 'Operating system',
            'reqprocessor' => 'Processor',
            'reqmemory'    => 'Memory',
            'reqgraphics'  => 'Graphics',
            'reqdiskspace' => 'Storage',
            'reqother'     => 'Also needed',
        ];

        $tiers  = ['minimal' => 'Minimum', 'recommended' => 'Recommended'];
        $blocks = [];

        foreach ($tiers as $key => $heading) {
            $fields = $value[$key] ?? null;

            if (! is_array($fields)) {
                continue;
            }

            $lines = [];

            foreach ($labels as $field => $label) {
                if ($text = $this->text($fields[$field] ?? null)) {
                    $lines[] = $label.': '.$text;
                }
            }

            if ($lines !== []) {
                $blocks[] = $heading."\n".implode("\n", $lines);
            }
        }

        // Nothing under either tier heading, but there is text in here somewhere.
        // Better to show it plainly than to drop it because it arrived in a shape
        // this method did not expect.
        return $blocks === [] ? $this->joinLines($value) : implode("\n\n", $blocks);
    }

    /**
     * What a buyer should know before purchasing.
     *
     * Two different things arrive under this heading and only one of them is a
     * restriction. `restrictionsNotice` is the real warning, and carries the text
     * that matters most: "this is a pre-order, the key is delivered on release".
     * `restrictions` is a set of PEGI content flags, which is age guidance rather
     * than anything limiting the sale, so it is labelled as such instead of being
     * presented as a restriction on buying.
     */
    private function restrictions(array $item): ?string
    {
        $parts = array_filter([$this->text($item['restrictionsNotice'] ?? null)]);

        $descriptors = [
            'pegi_violence'       => 'violence',
            'pegi_profanity'      => 'bad language',
            'pegi_discrimination' => 'discrimination',
            'pegi_drugs'          => 'drugs',
            'pegi_fear'           => 'scenes of fear',
            'pegi_gambling'       => 'gambling',
            'pegi_sex'            => 'sexual content',
            'pegi_online'         => 'online play',
        ];

        $flagged = [];

        foreach ($descriptors as $flag => $word) {
            if (! empty($item['restrictions'][$flag])) {
                $flagged[] = $word;
            }
        }

        if ($flagged !== []) {
            $parts[] = 'Content advice: '.implode(', ', $flagged).'.';
        }

        return $parts === [] ? null : implode("\n\n", $parts);
    }

    private function text($value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    // ---------------------------------------------------------------- money

    public function checkBalance(): array
    {
        $body = $this->attempt(
            'checkBalance',
            fn () => $this->readClient()->get('/v1/account/balance')->json(),
            null
        );

        if (! is_array($body) || ! isset($body['balance'])) {
            return [];
        }

        return [
            new SupplierBalance(
                currency: strtoupper((string) ($body['currency'] ?? 'EUR')),
                amount: (float) $body['balance'],
                sandbox: $this->isSandbox(),
            ),
        ];
    }

    /**
     * Keybin has no separate sandbox host -- there is exactly one environment,
     * and every order placed through it is real, with one narrow exception: a
     * small, named set of test product ids (testProductIds() below) that settle
     * with a "test" status and never draw on the wallet.
     *
     * This answers a different question from that list: "is the environment
     * itself a sandbox," which for Keybin is always false -- a verified,
     * structural fact about the connector, not a guess. It must not be derived
     * from whether any test product ids happen to be configured; that previously
     * made this always report "sandbox" regardless of whether a real order was
     * about to be placed, which is the one thing this label exists to warn about.
     * See testProductIds()'s own docblock for the order-level safety mechanism.
     */
    public function isSandbox(): bool
    {
        return false;
    }

    /**
     * Specific product ids whose orders settle with a "test" status and never
     * draw on the wallet -- the order-level safety mechanism Keybin actually
     * offers, distinct from (and not a substitute for) an environment-level
     * sandbox. Surfaced on the Integrations screen as its own figure, never
     * folded into the live/sandbox badge.
     *
     * @return array<int, string>
     */
    public function testProductIds(): array
    {
        return array_filter(array_map('trim', (array) $this->config('test_product_ids', [])));
    }

    /**
     * Place a real order.
     *
     * `customReference` carries the originating marketplace order, which is what
     * makes an indeterminate response reconcilable: the order can be read back by
     * our own reference rather than guessed at.
     *
     * `maxPrice` is sent deliberately. Keybin is a live marketplace and a listing's
     * price can move between the catalogue sync and the purchase; without a ceiling
     * we would accept whatever it had become.
     */
    public function placeOrder(
        string $supplierSku,
        int $quantity,
        string $idempotencyKey,
        array $context = []
    ): SupplierOrderResult {
        $client = $this->orderClient();

        $price = (float) ($context['unit_price'] ?? 0);

        if ($price <= 0) {
            return SupplierOrderResult::failed(
                'No price was given for this Keybin listing, so it cannot be purchased. '
                .'Buying without a ceiling accepts whatever the merchant has moved the price to.',
                ['request' => ['listingId' => $supplierSku]]
            );
        }

        $payload = [
            'customReference' => $idempotencyKey,
            'items'           => [[
                'listingId' => $supplierSku,
                'qty'       => $quantity,
                'price'     => $price,
                'maxPrice'  => (float) ($context['max_price'] ?? round($price * 1.05, 2)),
            ]],
        ];

        try {
            $response = $client->post('/v1/orders', $payload);
        } catch (Throwable $e) {
            Log::critical('[KEYBIN INDETERMINATE] No confirmed response for '.$idempotencyKey, [
                'error' => $e->getMessage(),
            ]);

            return SupplierOrderResult::unknown($e->getMessage(), ['request' => $payload]);
        }

        $body = $response->json() ?? [];

        if (! $response->successful()) {
            return SupplierOrderResult::failed(
                $body['message'] ?? ('Keybin returned HTTP '.$response->status()),
                ['request' => $payload, 'response' => $body]
            );
        }

        // An accepted order is not a delivered one. Reporting it as success with no
        // keys would mark the order fulfilled and leave the customer with nothing.
        $status = strtolower((string) ($body['status'] ?? ''));

        if (in_array($status, ['pending', 'processing', 'in_progress'], true)) {
            return SupplierOrderResult::unknown(
                'Keybin accepted the order but has not released the keys yet (status '.$status.'). '
                .'Read it back by custom reference before retrying; the money may already have moved.',
                ['request' => $payload, 'response' => $body]
            );
        }

        return SupplierOrderResult::success(
            reference: (string) ($body['id'] ?? $body['orderId'] ?? $idempotencyKey),
            deliveries: self::extractDeliveries($body),
            chargedAmount: isset($body['total']) ? (float) $body['total'] : null,
            chargedCurrency: strtoupper((string) ($body['currency'] ?? '')) ?: null,
            raw: ['request' => $payload, 'response' => $body],
        );
    }

    /**
     * The keys Keybin handed over.
     *
     * Image keys are a picture of a scratch card behind a link that needs our
     * credentials, so they are not passed to the buyer as a redemption URL. They
     * are recorded with the link in meta and left for a human, which is safer than
     * handing a customer a URL that will not open for them.
     *
     * @return DeliveredItem[]
     */
    public static function extractDeliveries(array $body): array
    {
        $deliveries = [];

        $items = $body['keys'] ?? $body['items'] ?? [];

        foreach ((array) $items as $item) {
            if (! is_array($item)) {
                continue;
            }

            foreach ((array) ($item['keys'] ?? [$item]) as $key) {
                if (! is_array($key)) {
                    $value = trim((string) $key);

                    if ($value !== '') {
                        $deliveries[] = DeliveredItem::fromSupplier($value);
                    }

                    continue;
                }

                $text = trim((string) ($key['key'] ?? $key['code'] ?? $key['text'] ?? ''));
                $image = trim((string) ($key['image'] ?? $key['imageUrl'] ?? ''));

                if ($text !== '') {
                    $deliveries[] = DeliveredItem::fromSupplier($text, DeliveredItem::TYPE_TEXT_CODE, array_filter([
                        'listing_id' => $key['listingId'] ?? $item['listingId'] ?? null,
                    ], fn ($v) => $v !== null));

                    continue;
                }

                if ($image !== '') {
                    $deliveries[] = DeliveredItem::fromSupplier(
                        $image,
                        DeliveredItem::TYPE_TEXT_CODE,
                        ['image_key' => true, 'needs_manual_delivery' => true]
                    );
                }
            }
        }

        return $deliveries;
    }

    public function getInvoices(CarbonInterface $from, CarbonInterface $to): array
    {
        $body = $this->attempt(
            'getInvoices',
            fn () => $this->readClient()->get('/v1/orders', ['page' => 1, 'take' => 100])->json(),
            null
        );

        $items = $body['data'] ?? [];

        return collect(is_array($items) ? $items : [])
            ->filter(function ($order) use ($from, $to) {
                if (! is_array($order) || empty($order['id']) || empty($order['createdAt'])) {
                    return false;
                }

                // Test orders never draw on the wallet, so recording them as costs
                // would invent spending that never happened.
                if (strtolower((string) ($order['status'] ?? '')) === 'test') {
                    return false;
                }

                return Carbon::parse($order['createdAt'])->betweenIncluded($from, $to);
            })
            ->map(fn ($order) => new SupplierInvoice(
                invoiceId: (string) $order['id'],
                issuedAt: Carbon::parse($order['createdAt']),
                amount: (float) ($order['total'] ?? 0),
                currency: strtoupper((string) ($order['currency'] ?? '')) ?: null,
                orderReference: $order['customReference'] ?? null,
                raw: $order,
            ))
            ->values()
            ->all();
    }
}
