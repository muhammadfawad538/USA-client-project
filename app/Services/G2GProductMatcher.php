<?php

namespace App\Services;

use App\Models\Product;
use App\Services\Catalog\StoreCategory;

/**
 * Matches a local (supplier) product to a G2G catalog product.
 *
 * The two sides name things completely differently:
 *
 *   local : "paypal 15 GBP WW"          brand, denomination, currency, region
 *   G2G   : "Gift Cards > PayPal > UK"  taxonomy, brand, region
 *
 * The denomination is deliberately not part of the G2G *product* name — on G2G a
 * denomination is an offer attribute hanging off the product — so matching happens
 * on brand plus region, and the value is applied later when the offer is built.
 *
 * The rule this class exists to enforce: never return a guess. Selling a UK code to
 * a buyer who paid for an AU one costs a refund and a rating hit, so a candidate
 * whose region contradicts the local product is rejected outright, and anything
 * below the confidence threshold is reported for review rather than used.
 */
class G2GProductMatcher
{
    /** Accept without review at or above this score. */
    public const CONFIDENT = 0.75;

    /** Below this a candidate is not considered a match at all. */
    public const PLAUSIBLE = 0.50;

    /**
     * Share of the score the brand can contribute. The remainder is reserved for
     * the region and platform bonuses so same-brand candidates stay separable.
     */
    private const BRAND_WEIGHT = 0.85;

    /** Regions that mean "sells anywhere". */
    private const GLOBAL_REGION = 'GLOBAL';

    /**
     * Region spellings seen across both catalogs, folded to one code each.
     * ISO-3166 alpha-2 is the canonical form, so UK folds to GB.
     */
    private const REGION_ALIASES = [
        'WW' => self::GLOBAL_REGION,
        'WORLDWIDE' => self::GLOBAL_REGION,
        'GLOBAL' => self::GLOBAL_REGION,
        'INTERNATIONAL' => self::GLOBAL_REGION,
        'ANY' => self::GLOBAL_REGION,
        'UK' => 'GB',
        'GBR' => 'GB',
        'GREATBRITAIN' => 'GB',
        'UNITEDKINGDOM' => 'GB',
        'USA' => 'US',
        'UNITEDSTATES' => 'US',
        'DEU' => 'DE',
        'GERMANY' => 'DE',
        'FRA' => 'FR',
        'FRANCE' => 'FR',
        'ESP' => 'ES',
        'SPAIN' => 'ES',
        'ITA' => 'IT',
        'ITALY' => 'IT',
        'NLD' => 'NL',
        'AUS' => 'AU',
        'CAN' => 'CA',
        'EUROPE' => 'EU',
        'EEA' => 'EU',
    ];

    /**
     * Generic second-level domain labels that sit between a name and its ccTLD
     * ("amazon.co.uk", "amazon.com.tr") -- organisational, not a country, so once
     * the trailing country segment is read off a domain-style token these are
     * dropped too rather than left dangling in the brand text.
     */
    private const DOMAIN_SLD_LABELS = ['COM', 'CO', 'ORG', 'NET', 'GOV', 'EDU', 'INFO', 'BIZ', 'MOBI', 'NAME'];

    /**
     * Currency codes that turn up as trailing tokens in local names. Needed to tell
     * "paysera 100 USD WW" (currency then region) from "razer 500 NOK EU", and to
     * stop a currency being mistaken for a region in "... Variable EUR".
     */
    private const CURRENCY_CODES = [
        'USD', 'EUR', 'GBP', 'CAD', 'AUD', 'NZD', 'CHF', 'PLN', 'INR', 'SEK',
        'NOK', 'DKK', 'JPY', 'CNY', 'HKD', 'SGD', 'MYR', 'THB', 'IDR', 'PHP',
        'VND', 'KRW', 'TRY', 'RUB', 'BRL', 'MXN', 'ARS', 'CLP', 'COP', 'PEN',
        'ZAR', 'AED', 'SAR', 'QAR', 'KWD', 'BHD', 'OMR', 'ILS', 'CZK', 'HUF',
        'RON', 'BGN', 'HRK', 'UAH', 'TWD', 'NGN', 'KES', 'EGP', 'PKR', 'BDT',
    ];

    /**
     * Platform spellings folded together, per the plan's note that Relograde may say
     * "Xbox One" where G2G expects "XB1".
     */
    private const PLATFORM_ALIASES = [
        'XBOXONE' => 'XBOX', 'XB1' => 'XBOX', 'XBOXSERIESX' => 'XBOX',
        'XBOXSERIESS' => 'XBOX', 'XBOXSERIESXS' => 'XBOX', 'XBOX360' => 'XBOX',
        'XBL' => 'XBOX', 'XBOXLIVE' => 'XBOX',
        'PLAYSTATION' => 'PSN', 'PLAYSTATIONNETWORK' => 'PSN', 'PS4' => 'PSN',
        'PS5' => 'PSN', 'PS3' => 'PSN', 'PSPLUS' => 'PSN', 'PSNCARD' => 'PSN',
        'NINTENDOSWITCH' => 'NINTENDO', 'SWITCH' => 'NINTENDO', 'ESHOP' => 'NINTENDO',
        'WINDOWS' => 'PC', 'STEAMPC' => 'PC',
    ];

    /**
     * Words that carry no identifying weight. "Gift Cards > Amazon > UK" and
     * "amazon 50 USD UK" should agree on the brand "amazon" once these are dropped.
     */
    private const NOISE_WORDS = [
        'gift', 'gifts', 'card', 'cards', 'giftcard', 'giftcards', 'voucher',
        'vouchers', 'code', 'codes', 'key', 'keys', 'topup', 'top', 'up',
        'credit', 'credits', 'digital', 'account', 'prepaid', 'pin', 'variable',
    ];

    /**
     * Pick the best candidate from a G2G product list.
     *
     * @param  array  $candidates  product_list entries from the G2G API
     * @return array{
     *     product: ?array, score: float, confident: bool,
     *     reason: string, runner_up: ?array, parsed: array
     * }
     */
    public function match(Product $product, array $candidates): array
    {
        $local = $this->parseLocalProduct($product);

        /*
         * A Game Key's brand_slug is sometimes its publisher ("hello games"
         * for "No Man's Sky"), which shares no words at all with G2G's own
         * title-branded listings -- scoring against brand_slug alone
         * rejected every candidate and sent the product to manual review
         * regardless of how good the fetched candidate list was.
         *
         * But brand_slug is not always the publisher: some suppliers already
         * populate it with the game's own (already concise) title, which
         * brandSimilarity() matches better than the fuller product name
         * (edition/volume words like "Year 2 Ultimate Pass" are deliberately
         * never stripped by Product::normaliseTitle(), so the full title can
         * score worse against a short G2G listing name than a clean
         * brand_slug does). So neither source is substituted for the other --
         * both are scored per candidate below, independently, and the better
         * of the two wins. Reuses Product::normaliseTitle() as-is, the exact
         * same normalisation identityFor() and tryCategoryCandidate() already
         * rely on, rather than a second title parser.
         */
        $titleLocal = null;

        if ($product->store_category === StoreCategory::GAME_KEYS) {
            $titleBrand = Product::normaliseTitle($product->name, $product->platform, $product->region_code);

            if ($titleBrand !== '' && $titleBrand !== $local['brand_raw']) {
                $titleLocal = $this->parseLocalProduct($product, $titleBrand);
            }
        }

        if (empty($candidates)) {
            return $this->result(null, 0.0, 'G2G returned no candidate products to match against.', $local);
        }

        $scored = [];

        foreach ($candidates as $candidate) {
            $name = $candidate['product_name'] ?? '';
            if ($name === '') {
                continue;
            }

            $remote = $this->parseG2GProductName($name);
            $assessment = $this->score($local, $remote);

            if ($titleLocal !== null) {
                $titleAssessment = $this->score($titleLocal, $remote);

                if (! $titleAssessment['rejected']
                    && ($assessment['rejected'] || $titleAssessment['score'] > $assessment['score'])
                ) {
                    $assessment = $titleAssessment;
                }
            }

            if ($assessment['rejected']) {
                continue;
            }

            $scored[] = [
                'product' => $candidate,
                'score'   => $assessment['score'],
                'remote'  => $remote,
            ];
        }

        if (empty($scored)) {
            return $this->result(
                null,
                0.0,
                sprintf(
                    'No candidate matched brand "%s"%s. Checked %d candidate(s).',
                    $local['brand'],
                    $local['region'] ? ' in region '.$local['region'] : '',
                    count($candidates)
                ),
                $local
            );
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        $best     = $scored[0];
        $runnerUp = $scored[1] ?? null;

        // Two candidates that score the same are indistinguishable on the evidence
        // available. Picking either one is the coin flip that delivers wrong-region
        // codes, so hand it to a human instead.
        if ($runnerUp && abs($best['score'] - $runnerUp['score']) < 0.01) {
            return $this->result(
                null,
                $best['score'],
                sprintf(
                    'Ambiguous: "%s" and "%s" score identically (%.2f). Needs a manual mapping.',
                    $best['product']['product_name'] ?? '?',
                    $runnerUp['product']['product_name'] ?? '?',
                    $best['score']
                ),
                $local,
                $runnerUp['product']
            );
        }

        if ($best['score'] < self::PLAUSIBLE) {
            return $this->result(
                null,
                $best['score'],
                sprintf(
                    'Best candidate "%s" scored %.2f, below the %.2f floor.',
                    $best['product']['product_name'] ?? '?',
                    $best['score'],
                    self::PLAUSIBLE
                ),
                $local,
                $runnerUp['product'] ?? null
            );
        }

        return $this->result(
            $best['product'],
            $best['score'],
            sprintf('Matched "%s" with score %.2f.', $best['product']['product_name'] ?? '?', $best['score']),
            $local,
            $runnerUp['product'] ?? null
        );
    }

    /**
     * Score one local/remote pair between 0 and 1, or reject it outright.
     *
     * @return array{score: float, rejected: bool}
     */
    private function score(array $local, array $remote): array
    {
        // Region gate. Only applied when both sides state a region: an explicit
        // disagreement (AU vs UK) is the wrong-item failure and is never worth
        // scoring. A global product satisfies any request.
        if ($local['region'] && $remote['region']) {
            $compatible = $local['region'] === $remote['region']
                || $remote['region'] === self::GLOBAL_REGION
                || $local['region'] === self::GLOBAL_REGION;

            if (! $compatible) {
                return ['score' => 0.0, 'rejected' => true];
            }
        }

        $brand = $this->brandSimilarity($local['brand'], $remote['brand']);

        if ($brand <= 0.0) {
            return ['score' => 0.0, 'rejected' => true];
        }

        // The brand is capped below 1.0 on purpose, so the region and platform
        // bonuses have room to separate candidates. Without that headroom two
        // same-brand products both saturate at 1.0 and become indistinguishable —
        // which is how "Amazon > UK" and "Amazon > Global" ended up tied.
        $score = $brand * self::BRAND_WEIGHT;

        // Prefer an exact region hit over a global fallback, so "amazon ... UK"
        // takes "Amazon > UK" rather than "Amazon > Global" when both are offered.
        if ($local['region'] && $remote['region']) {
            $score += $local['region'] === $remote['region'] ? 0.15 : 0.03;
        }

        if ($local['platform'] && $remote['platform']) {
            $score += $local['platform'] === $remote['platform'] ? 0.05 : -0.25;
        }

        return ['score' => max(0.0, min(1.0, $score)), 'rejected' => false];
    }

    /**
     * Brand comparison, strongest signal first. Returns 0 when the two are
     * unrelated — deliberately not a floor value, because "unrelated" must be able
     * to reject rather than merely rank low.
     */
    private function brandSimilarity(string $local, string $remote): float
    {
        if ($local === '' || $remote === '') {
            return 0.0;
        }

        if ($local === $remote) {
            return 1.0;
        }

        $localTokens  = array_values(array_filter(explode(' ', $local)));
        $remoteTokens = array_values(array_filter(explode(' ', $remote)));

        if (empty($localTokens) || empty($remoteTokens)) {
            return 0.0;
        }

        $shared = array_intersect($localTokens, $remoteTokens);

        if (! empty($shared)) {
            $overlap = count($shared) / max(count($localTokens), count($remoteTokens));

            // A single shared word out of many is weak evidence — this is what let
            // the old matcher pair anything containing "free" with "Free Fire", and
            // "steam" with the unrelated "Langoth PC - Steam" (a single word buried
            // in someone else's three-word title). The overlap floor applies before
            // the containment bonus below, not just the graded score beneath it --
            // full containment on its own used to bypass this floor entirely, which
            // is exactly what let a one-word brand claim a match against any longer
            // name that merely happened to contain it somewhere.
            if ($overlap < 0.5) {
                return 0.0;
            }

            // Every word of the shorter side appears in the longer one, and the
            // longer side isn't more than twice its length ("paypal" inside "paypal
            // gift card", "rewarble dana" inside "advanced cash rewarble dana",
            // "steam" inside "steam wallet") -- strong evidence once the overlap
            // floor above has already ruled out a short word merely being buried in
            // an otherwise unrelated, much longer name.
            if (count($shared) === count($localTokens) || count($shared) === count($remoteTokens)) {
                return 0.90;
            }

            return 0.60 + ($overlap * 0.25);
        }

        // Last resort: character similarity, for spelling and spacing differences
        // ("playstation" vs "play station"). Scaled so it can never reach the
        // confident band on its own.
        similar_text($local, $remote, $percent);

        return $percent >= 85.0 ? 0.55 + (($percent - 85.0) / 100) : 0.0;
    }

    /**
     * Split a local supplier name into its parts.
     *
     * "paypal 15 GBP WW"              → paypal / 15 / GBP / GLOBAL
     * "Rewarble Luxon Pay Variable EUR" → rewarble luxon pay / null / EUR / null
     * "Free Fire 210 + 21 Diamonds", no region_code → free fire diamonds / 210 / null / GLOBAL
     */
    public function parseLocalProduct(Product $product, ?string $brandOverride = null): array
    {
        $raw = (string) $product->name;

        $region      = null;
        $currency    = null;
        $denomination = null;

        $tokens = preg_split('/\s+/', trim($raw)) ?: [];

        // Walk from the right: region and currency live at the end of these names.
        for ($i = count($tokens) - 1; $i >= 0; $i--) {
            // A domain-style token ("Amazon.com.tr") names its region the same way
            // a standalone trailing one does, just fused onto the brand text instead
            // of space-separated -- checked on the raw token, before punctuation is
            // stripped, since that's what would otherwise erase the dots and collapse
            // it into one unreadable word.
            if ($region === null) {
                [$cleaned, $domainRegion] = $this->extractDomainRegion($tokens[$i]);

                if ($domainRegion !== null) {
                    $region = $domainRegion;

                    if ($cleaned === '') {
                        unset($tokens[$i]);
                        continue;
                    }

                    $tokens[$i] = $cleaned;
                }
            }

            $token = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $tokens[$i]));

            if ($token === '') {
                continue;
            }

            if ($currency === null && in_array($token, self::CURRENCY_CODES, true)) {
                $currency = $token;
                unset($tokens[$i]);
                continue;
            }

            if ($region === null && $this->looksLikeRegion($token)) {
                $region = $this->normalizeRegion($token);
                unset($tokens[$i]);
                continue;
            }

            if ($denomination === null && is_numeric($token)) {
                $denomination = (float) $token;
            }
        }

        // The name is checked first because it is the more specific claim when it
        // makes one at all ("Amazon.com.tr" names a country the product column
        // might not). Only once the name has said nothing does the dedicated
        // column get a turn -- it is curated, supplier-reported data, but it is
        // also broader ("region_code" is one value for the whole catalog row,
        // where a name can call out a variant the column doesn't distinguish).
        if ($region === null && $product->region_code) {
            $region = $this->normalizeRegion($product->region_code);
        }

        // Still nothing: this is what a supplier omitting a region actually
        // means, not "unknown". Relograde reports a country only when a card is
        // locked to one; leaving it blank is how it says a product isn't. Left as
        // null instead, this product's region silently never took part in
        // scoring at all -- every regional G2G variant of the right brand tied on
        // brand alone, which is exactly the shape behind the Steam Wallet/Mobile
        // Legends/Free Fire failures. Treating it as GLOBAL_REGION is what lets
        // the region bonus already in score() distinguish a genuine "Global"
        // G2G listing (exact match, the strong bonus) from a country-locked one
        // (compatible only, the weak bonus) instead of not scoring region at all.
        if ($region === null) {
            $region = self::GLOBAL_REGION;
        }

        // The product's own columns are more reliable than the name when present.
        if ($product->face_value_currency) {
            $currency = strtoupper($product->face_value_currency);
        }

        if ($product->face_value_amount !== null) {
            $denomination = (float) $product->face_value_amount;
        }

        // Without a brand_slug, whatever's left of the name after region/currency/
        // denomination stripping is the only brand signal available -- but a
        // platform word left standing in it ("3DMark Steam Key" -> "3DMark
        // Steam") gets folded into the brand and then falsely agrees with an
        // unrelated same-platform listing ("Steam Wallet"). detectPlatform()
        // already reads the platform from $raw separately below, so dropping
        // these words here costs nothing -- unless doing so would leave nothing
        // but numbers behind (a name that is only a platform word plus a
        // denomination, e.g. "Steam 10 USD"), which keeps the platform word
        // rather than parsing to a numeric-only, meaningless brand.
        if ($brandOverride !== null && $brandOverride !== '') {
            $brandSource = $brandOverride;
        } elseif ($product->brand_slug) {
            $brandSource = $product->brand_slug;
        } else {
            $withoutPlatformWords = array_values(array_filter(
                $tokens,
                fn ($token) => ! $this->isPlatformWord($token)
            ));

            $stillHasAWord = array_filter($withoutPlatformWords, fn ($token) => ! is_numeric($token)) !== [];

            $brandSource = implode(' ', $stillHasAWord ? $withoutPlatformWords : $tokens);
        }

        return [
            'brand'        => $this->normalizeBrand($brandSource),
            'brand_raw'    => $brandSource,
            'region'       => $region,
            'currency'     => $currency,
            'denomination' => $denomination,
            'platform'     => $this->detectPlatform($raw),
            'source'       => $raw,
        ];
    }

    /**
     * Split a G2G catalog name: "Gift Cards > Amazon > UK".
     *
     * The last segment is a region only when it reads like one — "Gift Cards >
     * Apex Legends Coin Xbox > Global" has a real region, but a two segment name
     * may not, and treating a brand word as a region would reject valid matches.
     */
    public function parseG2GProductName(string $name): array
    {
        $segments = array_values(array_filter(array_map('trim', explode('>', $name)), fn ($s) => $s !== ''));

        if (empty($segments)) {
            return ['brand' => '', 'brand_raw' => '', 'region' => null, 'platform' => null, 'source' => $name];
        }

        $region = null;

        if (count($segments) > 1) {
            $last  = end($segments);
            $token = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $last));

            if ($this->looksLikeRegion($token)) {
                $region = $this->normalizeRegion($token);
                array_pop($segments);
            }
        }

        // Drop the leading taxonomy ("Gift Cards", "Game Points") once the brand
        // segments are known, so it cannot be mistaken for part of the brand.
        if (count($segments) > 1) {
            array_shift($segments);
        }

        $brandRaw = implode(' ', $segments);

        return [
            'brand'     => $this->normalizeBrand($this->stripTrailingPlatformDecoration($brandRaw)),
            'brand_raw' => $brandRaw,
            'region'    => $region,
            'platform'  => $this->detectPlatform($name),
            'source'    => $name,
        ];
    }

    /**
     * Drop platform decoration G2G appends to the END of a brand segment
     * ("Trailmakers PC - Steam", "Grim Dawn PC - Steam") before scoring --
     * confirmed live, this diluted a short local title's overlap against
     * the remote brand enough to fail brandSimilarity()'s 50% floor outright
     * ("trailmakers" vs "trailmakers pc steam" = 1/3 = 0.33, rejected).
     *
     * Trailing-only, not anywhere in the string: a brand that is itself
     * genuinely named after a platform ("Steam Wallet", "PlayStation
     * Network") must never be touched, since the platform word there is
     * the actual brand identity, not decoration appended after a real
     * title. Walking from the end and stopping at the first token that is
     * neither a platform word nor pure punctuation is what tells the two
     * apart generically: "Steam Wallet"'s last token is "Wallet" -- not a
     * platform word -- so the scan never even starts; "Grim Dawn PC -
     * Steam"'s last token is "Steam", which strips, then "-", then "PC",
     * stopping at "Dawn".
     *
     * isPlatformWord() is reused as-is (already word-boundary-safe --
     * "PCMark" is one token, never confused with "PC"). Never strips down
     * to nothing: if every token would be removed, the original text is
     * kept, the same fallback parseLocalProduct()'s own platform-word
     * filtering already uses.
     */
    private function stripTrailingPlatformDecoration(string $value): string
    {
        $tokens = preg_split('/\s+/', trim($value)) ?: [];

        while (! empty($tokens)) {
            $last = end($tokens);
            $normalized = preg_replace('/[^A-Za-z0-9]/', '', $last) ?? '';

            if ($normalized !== '' && ! $this->isPlatformWord($last)) {
                break;
            }

            array_pop($tokens);
        }

        return $tokens === [] ? $value : implode(' ', $tokens);
    }

    /**
     * Reduce a brand to comparable words: lowercase, punctuation stripped,
     * noise words removed. "Rewarble-Dana" and "Rewarble DANA Gift Card" both
     * become "rewarble dana".
     */
    public function normalizeBrand(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '';

        $tokens = array_filter(
            preg_split('/\s+/', trim($value)) ?: [],
            fn ($t) => $t !== '' && ! in_array($t, self::NOISE_WORDS, true) && ! is_numeric($t)
        );

        // Everything was noise ("Gift Card 50") — fall back to the stripped string
        // so the comparison has something to work with.
        if (empty($tokens)) {
            return trim(preg_replace('/\s+/', ' ', $value) ?? '');
        }

        return implode(' ', $tokens);
    }

    /** Fold a region spelling to its canonical code. */
    public function normalizeRegion(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $key = strtoupper(preg_replace('/[^A-Za-z]/', '', $value) ?? '');

        if ($key === '') {
            return null;
        }

        return self::REGION_ALIASES[$key] ?? $key;
    }

    /**
     * A token is a region if it is a known alias, or a bare two-letter code that is
     * not a currency. Three-letter tokens are only regions when explicitly aliased,
     * which keeps "EUR" and "USD" out.
     */
    private function looksLikeRegion(string $token): bool
    {
        if ($token === '') {
            return false;
        }

        if (isset(self::REGION_ALIASES[$token])) {
            return true;
        }

        if (in_array($token, self::CURRENCY_CODES, true)) {
            return false;
        }

        return strlen($token) === 2 && ctype_alpha($token);
    }

    /**
     * Read a region off a domain-style token, e.g. "Amazon.com.tr" -> ["Amazon",
     * "TR"], "store.co.uk" -> ["store", "GB"], "brand.de" -> ["brand", "DE"].
     * Generic ccTLD parsing, not a lookup keyed to any particular brand or suffix:
     * the country is whatever trails the dots and passes the same looksLikeRegion()
     * test a standalone token would.
     *
     * @return array{0: string, 1: ?string} [cleaned token with the suffix removed, region or null]
     */
    private function extractDomainRegion(string $rawToken): array
    {
        if (! str_contains($rawToken, '.')) {
            return [$rawToken, null];
        }

        $segments = array_values(array_filter(explode('.', $rawToken), fn ($s) => $s !== ''));

        if (count($segments) < 2) {
            return [$rawToken, null];
        }

        $last = strtoupper(preg_replace('/[^A-Za-z]/', '', end($segments)) ?? '');

        if (! $this->looksLikeRegion($last)) {
            return [$rawToken, null];
        }

        $region = $this->normalizeRegion($last);
        array_pop($segments);

        // The generic second-level label of a ccSLD ("co.uk", "com.tr", "com.au")
        // is part of the domain construction, not the brand -- drop it too so only
        // the actual name is left over for the brand fallback.
        if (! empty($segments) && in_array(strtoupper(end($segments)), self::DOMAIN_SLD_LABELS, true)) {
            array_pop($segments);
        }

        return [implode('.', $segments), $region];
    }

    /** Spot a platform mentioned anywhere in a product name. */
    public function detectPlatform(string $name): ?string
    {
        $collapsed = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name) ?? '');

        foreach (self::PLATFORM_ALIASES as $alias => $canonical) {
            if (str_contains($collapsed, $alias)) {
                return $canonical;
            }
        }

        foreach (['STEAM', 'XBOX', 'PSN', 'NINTENDO', 'PC'] as $platform) {
            if (str_contains($collapsed, $platform)) {
                return $platform;
            }
        }

        return null;
    }

    /** Whether a single name token is a platform spelling rather than part of a brand -- same vocabulary detectPlatform() reads off the whole name. */
    private function isPlatformWord(string $token): bool
    {
        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $token) ?? '');

        if ($normalized === '') {
            return false;
        }

        if (array_key_exists($normalized, self::PLATFORM_ALIASES) || in_array($normalized, self::PLATFORM_ALIASES, true)) {
            return true;
        }

        return in_array($normalized, ['STEAM', 'XBOX', 'PSN', 'NINTENDO', 'PC'], true);
    }

    private function result(?array $product, float $score, string $reason, array $parsed, ?array $runnerUp = null): array
    {
        return [
            'product'   => $product,
            'score'     => round($score, 4),
            'confident' => $product !== null && $score >= self::CONFIDENT,
            'reason'    => $reason,
            'runner_up' => $runnerUp,
            'parsed'    => $parsed,
        ];
    }
}
