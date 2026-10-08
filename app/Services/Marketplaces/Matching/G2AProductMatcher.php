<?php

namespace App\Services\Marketplaces\Matching;

use App\Models\G2AProduct;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Match a DigVault Product to a cached G2A catalogue row (g2a_products),
 * confidently or not at all.
 *
 * Deliberately a clean-room implementation, not a refactor of
 * G2GProductMatcher or SyncProductToG2GJob's own brand-discovery methods --
 * neither is touched or shared with this class. The underlying PRINCIPLES
 * this reuses (proven, generic, and confirmed safe across many Game Key
 * fixes this engagement already made) are:
 *
 *   - Normalised-title token coverage, denominated by the LOCAL side, with
 *     a full-containment floor for short local titles (the Trailmakers/
 *     Worms Revolution/Wolfenstein II shape).
 *   - A full-remote-containment tier that can outrank a higher raw score,
 *     but only after dominance pruning removes any candidate whose shared
 *     tokens are a strict subset of another qualifying candidate's (the
 *     Sims 4 "generic umbrella brand" shape).
 *   - A small, closed set of grammatical stopwords (never "the" -- the
 *     Ubisoft Connect lesson) plus generic industry/decoration words,
 *     excluded from counting as identity evidence on either side.
 *   - A numeric sequel/entry guard.
 *   - Platform-aware tiebreaking.
 *
 * What's different here, deliberately, because G2A's catalogue shape is
 * different from G2G's:
 *
 *   - G2A exposes platform/region as real, structured fields (confirmed
 *     live: g2a_products.platform/region), not text buried in a decorated
 *     name -- so platform/region are compared directly, as a hard
 *     compatibility gate, not inferred from tokens with a guarded
 *     "bare PC" fallback the way SyncProductToG2GJob's attribute-stage
 *     matching needs to.
 *   - G2A also exposes a structured `publisher` field -- a direct,
 *     reliable comparison G2G's own publisher/brand_slug matching never
 *     had (it had to compare a publisher string against decorated product
 *     titles). Used here only as a tiebreak signal, never a gate, since
 *     it is confirmed sparse on G2A's own side.
 *   - There is no later attribute-resolution stage downstream of this
 *     match the way G2G's "_Series" attribute groups give it one, so the
 *     numeric guard here is symmetric (a number stated by either side and
 *     not matched by the other disqualifies), not G2G's asymmetric
 *     allow-local-only-states-a-number rule -- that exception existed
 *     specifically because G2G could resolve "Yakuza 0" vs "Yakuza" one
 *     stage later; G2A's catalogue is one row per SKU with nothing later
 *     to resolve it, so an unconfirmed number on either side is treated
 *     with full caution instead.
 *   - A genuine, unbroken tie at the very top (same tier, same score, same
 *     publisher-match state, same token-count gap) is reported as
 *     ambiguous rather than silently broken by an arbitrary id comparison
 *     -- this class is the final word on a product_id, not a narrowing
 *     step feeding a stricter downstream gate the way G2G's brand
 *     discovery is, so an unbroken tie here must fail closed.
 */
class G2AProductMatcher
{
    /**
     * A partial-majority floor is not safe for a short local title -- see
     * SyncProductToG2GJob's own proven reasoning (the Worms Revolution
     * shape: a two-token local title sharing only its franchise word with
     * an unrelated remote title lands exactly on a 0.5 floor by
     * coincidence). Full containment is required instead whenever the
     * local side has this many meaningful tokens or fewer.
     */
    private const SHORT_LOCAL_TOKEN_LIMIT = 2;

    /** The general coverage floor for a local title longer than SHORT_LOCAL_TOKEN_LIMIT. */
    private const MIN_LOCAL_TOKEN_COVERAGE = 0.5;

    /**
     * The score a qualifying (tier-2) candidate must clear to be reported
     * confident rather than sent to review. Deliberately independent of,
     * but numerically the same as, G2GProductMatcher::CONFIDENT -- that
     * class's own downstream score/commission gate is what lets G2G trust
     * a 0.5-coverage brand-discovery candidate; this matcher has no such
     * later gate, so it holds itself to that same bar directly. A
     * tier-1 (full remote containment) candidate is strong identity
     * evidence on its own and is never held to this score bar.
     */
    private const CONFIDENT_COVERAGE = 0.75;

    /**
     * Closed-class English grammatical connector words -- never brand- or
     * game-specific. Deliberately excludes "the": a local title whose
     * platform column and own title text disagree on spacing/wording
     * around a word like "the" is exactly the shape that regressed when
     * G2G's own version of this list briefly included it (the Ubisoft
     * Connect case). Only words that can never themselves be a title's
     * identity belong here.
     */
    private const STOPWORDS = ['a', 'an', 'and', 'of'];

    /**
     * Generic industry/decoration vocabulary -- describes a kind of
     * release or company, never a specific one, so never counted as
     * identity evidence on either side.
     */
    private const DECORATION_WORDS = [
        'games', 'entertainment', 'studios', 'interactive', 'edition',
        'definitive', 'ultimate', 'deluxe', 'goty', 'remastered',
        'collection', 'complete', 'bundle', 'pack',
    ];

    /**
     * A closed, generic, industry-standard vocabulary of words that name a
     * specific packaging/content TIER of a release -- "what you actually
     * get" -- as distinct from DECORATION_WORDS above, which only
     * describes "what kind of release this generally is" and is already
     * excluded from identity scoring entirely. These are never excluded
     * from scoring; they are checked separately, by editionQualifiers(),
     * as a hard compatibility gate: confirmed live (real validation
     * against the actual synced G2A sandbox catalogue) that a base game
     * can otherwise confidently "match" a Season Pass, or one real edition
     * can confidently "match" an entirely different one, purely because
     * the rest of the title's tokens agree.
     *
     * Two-word industry idioms ("day one edition", "season pass", "game
     * of the year") are folded to a single canonical token by
     * editionQualifiers() before this list is checked against, so neither
     * word of either phrase needs its own (riskier, more generic-sounding)
     * single-word entry here.
     *
     * Never a game, publisher, or studio name -- every entry here is a
     * term G2A/G2G/every other marketplace already uses structurally
     * across virtually all single-player titles, the same kind of claim
     * DECORATION_WORDS already makes for its own list.
     *
     * Deliberately excludes 'collection', 'bundle', 'pack', 'dlc',
     * 'expansion', 'addon': a content-grouping word like those can
     * legitimately appear on ONLY the candidate side for an already-correct
     * match, where the local title instead names the specific content
     * directly (the confirmed, already-tested Sims 4 shape: local
     * "Discover University", candidate "Discover University DLC" --
     * rejecting that on an asymmetric "dlc" qualifier would be a false
     * negative, not a safeguard). None of the real, confirmed false
     * positives this list exists to catch needed those six words -- they
     * are either a genuine packaging-TIER word already covered below, or
     * caught separately by the raw local-token containment check this
     * class's match() also applies.
     */
    private const EDITION_QUALIFIER_WORDS = [
        'special', 'legendary', 'definitive', 'standard', 'gold', 'premium',
        'deluxe', 'ultimate', 'goty', 'complete', 'enhanced', 'anniversary',
        'remastered', 'collectors', 'collector', 'dayone', 'seasonpass',
    ];

    /**
     * Two-word industry idioms, matched as exact phrases on the raw
     * (lowercased, whitespace-collapsed) title text before tokenization,
     * and folded to the single canonical token on the right -- which is
     * itself one of the EDITION_QUALIFIER_WORDS above, so no separate
     * handling is needed once the fold has happened.
     */
    private const EDITION_QUALIFIER_PHRASES = [
        'day one'            => 'dayone',
        'season pass'        => 'seasonpass',
        'game of the year'   => 'goty',
    ];

    /**
     * Canonical platform key => every raw platform string (collapsed to
     * uppercase, alphanumeric-only) it is recognised by. Storefront/platform
     * naming is a cross-marketplace fact (Steam/PC/Windows are the same
     * storefront everywhere), not proprietary G2G logic -- this is an
     * independent definition, not a shared one, per this task's own
     * instruction not to refactor G2G yet.
     */
    private const PLATFORM_ALIASES = [
        'steam'       => ['STEAM', 'PC', 'WINDOWS'],
        'xbox'        => ['XBOX', 'XBOXONE', 'XBOXSERIESX', 'XBOXSERIESS', 'XB1'],
        'playstation' => ['PLAYSTATION', 'PSN', 'PS3', 'PS4', 'PS5'],
        'nintendo'    => ['NINTENDO', 'SWITCH'],
        'ea'          => ['EA', 'ORIGIN', 'EAAPP', 'EAPLAY'],
    ];

    /** Region strings that are compatible with any other region -- no real geographic restriction stated. */
    private const UNIVERSAL_REGIONS = ['', 'GLOBAL', 'WORLDWIDE', 'WW', 'ALL'];

    /**
     * @param  ?Collection<int, G2AProduct>  $candidates  Defaults to the whole local
     *         cache when omitted -- tests pass a small synthetic collection directly.
     *
     * @return array{
     *     product: ?array, confident: bool, reason: string,
     *     runner_up: ?array
     * }
     */
    public function match(Product $product, ?Collection $candidates = null): array
    {
        $candidates ??= G2AProduct::all();

        $localTitle = Product::normaliseTitle($product->name, $product->platform, $product->region_code);

        if (trim($localTitle) === '') {
            return $this->result(null, false, 'The product has no usable title to match against.');
        }

        $localTokens          = $this->meaningfulTokens($localTitle);
        $localMeaningfulCount = count($localTokens);
        $localNumber          = $this->trailingNumber($localTitle);
        $localPlatformKey     = $this->platformKey((string) $product->platform);
        $localRegionKey       = $this->regionKey((string) $product->region_code);
        $localPublisherTokens = $this->meaningfulTokens((string) $product->brand_slug);
        $localQualifiers      = $this->editionQualifiers($localTitle);

        $requiredCoverage = $localMeaningfulCount <= self::SHORT_LOCAL_TOKEN_LIMIT
            ? 1.0
            : self::MIN_LOCAL_TOKEN_COVERAGE;

        $qualifying = [];

        foreach ($candidates as $candidate) {
            $candidateName = (string) $candidate->name;

            if (trim($candidateName) === '') {
                continue;
            }

            // Numeric guard, symmetric -- see this class's own docblock for
            // why this differs from SyncProductToG2GJob's asymmetric rule.
            $candidateNumber = $this->trailingNumber($candidateName);

            if ($localNumber !== $candidateNumber) {
                continue;
            }

            // Platform: a hard compatibility gate, not a token inference --
            // G2A's own field is structured and reliable, confirmed live.
            $candidatePlatformKey = $this->platformKey((string) $candidate->platform);

            if ($localPlatformKey !== '' && $candidatePlatformKey !== '' && $localPlatformKey !== $candidatePlatformKey) {
                continue;
            }

            // Region: compatible if either side states none, either is
            // universal, or they state the same region.
            $candidateRegionKey = $this->regionKey((string) $candidate->region);

            if (! $this->regionsCompatible($localRegionKey, $candidateRegionKey)) {
                continue;
            }

            // Edition/variant compatibility -- confirmed necessary by live
            // validation against the real synced G2A sandbox catalogue: a
            // base game and its own Season Pass, or two genuinely different
            // named editions, otherwise confidently "match" purely because
            // the rest of the title agrees. A conflict here (one side
            // states a qualifier the other doesn't, or they state different
            // ones) disqualifies outright, the same as the numeric/
            // platform/region gates above -- see EDITION_QUALIFIER_WORDS's
            // own docblock. Both stating nothing, or both stating the
            // identical qualifier, passes through unaffected.
            $candidateQualifiers = $this->editionQualifiers($candidateName);

            if (! $this->editionQualifiersMatch($localQualifiers, $candidateQualifiers)) {
                continue;
            }

            $candidateTokens = $this->meaningfulTokens($candidateName);
            $shared          = $this->sharedTokens($localTokens, $candidateTokens);

            if (empty($localTokens) || empty($candidateTokens) || empty($shared)) {
                continue;
            }

            $localCoverage  = count($shared) / count($localTokens);
            $remoteCoverage = count($shared) / count($candidateTokens);

            // count(shared) === count(candidateTokens), not a float-equality
            // check against 1.0 -- PHP's `/` returns an int, not a float,
            // when it divides evenly, so a `=== 1.0` check would silently
            // never match (the exact bug already confirmed once in
            // SyncProductToG2GJob's own equivalent method).
            $isFullRemoteContainment = count($shared) === count($candidateTokens) && count($candidateTokens) >= 2;

            if (! $isFullRemoteContainment && $localCoverage < $requiredCoverage) {
                continue;
            }

            // Every local token must be LITERALLY present among the
            // candidate's own tokens -- not merely in the dedup-collapsed
            // $shared set sharedTokens() builds for scoring. A substring
            // collapse ("war" riding along with "warhammer") can make a
            // fully-explained local title score below 1.0 for a reason
            // that has nothing to do with anything actually being missing
            // (confirmed live: "Total War: WARHAMMER II" scores 0.75 this
            // way, yet every one of its own tokens is genuinely present in
            // the candidate) -- array_diff here, not the shared set, is
            // what tells that apart from a real, unexplained leftover word
            // (confirmed live: "Euro Truck Simulator 2 - Scandinavia"
            // against the bare base game, where "scandinavia" is simply
            // never present in the candidate at all).
            $rawLocalContainment = empty(array_diff($localTokens, $candidateTokens));

            $publisherTokens = $this->meaningfulTokens((string) $candidate->publisher);
            $publisherMatches = ! empty($localPublisherTokens)
                && ! empty($publisherTokens)
                && ! empty($this->sharedTokens($localPublisherTokens, $publisherTokens));

            $qualifying[] = [
                'candidate'        => $candidate,
                'shared'           => $shared,
                'tier'             => $isFullRemoteContainment ? 1 : 2,
                'score'            => $localCoverage,
                'publisherMatches' => $publisherMatches,
                'gap'              => abs($localMeaningfulCount - count($candidateTokens)),
                'rawContainment'   => $rawLocalContainment,
            ];
        }

        if (empty($qualifying)) {
            return $this->result(null, false, 'No G2A catalogue candidate matched this product.');
        }

        // Dominance pruning: a candidate whose shared-token set is a strict
        // subset of another qualifying candidate's is removed from
        // contention entirely, before ranking -- the Sims 4 shape.
        $survivors = array_values(array_filter($qualifying, function ($item) use ($qualifying) {
            foreach ($qualifying as $other) {
                if ($other === $item) {
                    continue;
                }

                if (count($item['shared']) < count($other['shared'])
                    && empty(array_diff($item['shared'], $other['shared']))
                ) {
                    return false;
                }
            }

            return true;
        }));

        usort($survivors, function ($a, $b) {
            return $a['tier'] <=> $b['tier']
                ?: $b['score'] <=> $a['score']
                ?: (int) $b['publisherMatches'] <=> (int) $a['publisherMatches']
                ?: $a['gap'] <=> $b['gap']
                ?: (string) $a['candidate']->product_id <=> (string) $b['candidate']->product_id;
        });

        $best     = $survivors[0];
        $runnerUp = $survivors[1] ?? null;

        // A genuine, unbroken tie on every real signal -- not resolved by
        // the final product_id comparison alone -- is ambiguous, not
        // confident. Unlike G2G's brand discovery (a narrowing step with a
        // stricter downstream gate to catch a bad tie-break), this
        // matcher's own output is the final word, so it must fail closed
        // here itself.
        $tied = $runnerUp !== null
            && $best['tier'] === $runnerUp['tier']
            && $best['score'] === $runnerUp['score']
            && $best['publisherMatches'] === $runnerUp['publisherMatches']
            && $best['gap'] === $runnerUp['gap'];

        if ($tied) {
            return $this->result(
                null,
                false,
                sprintf(
                    'Ambiguous: "%s" and "%s" match equally well.',
                    $best['candidate']->name,
                    $runnerUp['candidate']->name
                ),
                $this->candidateArray($runnerUp['candidate']),
                $best['score']
            );
        }

        // Every local token must be literally present in the candidate
        // (rawContainment) regardless of tier -- tier 1 ("full remote
        // containment") only guarantees every CANDIDATE token is present in
        // local, not the reverse, so a short/generic candidate can still be
        // fully remote-contained in a local title that states real extra
        // content of its own (the confirmed Scandinavia/Obsidian Edition
        // shape: "Euro Truck Simulator 2" is fully contained in "Euro Truck
        // Simulator 2 - Scandinavia", qualifying as tier 1, yet the local
        // title's own extra "scandinavia" token is never explained by that
        // candidate at all). A tier-1 candidate is still never held to the
        // separate score bar, only to rawContainment.
        $confident = $best['rawContainment'] && ($best['tier'] === 1 || $best['score'] >= self::CONFIDENT_COVERAGE);

        return $this->result(
            $this->candidateArray($best['candidate']),
            $confident,
            $confident
                ? sprintf('Matched "%s" (score %.2f, tier %d).', $best['candidate']->name, $best['score'], $best['tier'])
                : sprintf('Best candidate "%s" scored %.2f, below the %.2f confidence floor.', $best['candidate']->name, $best['score'], self::CONFIDENT_COVERAGE),
            $runnerUp ? $this->candidateArray($runnerUp['candidate']) : null,
            $best['score']
        );
    }

    private function candidateArray(G2AProduct $candidate): array
    {
        return [
            'product_id' => $candidate->product_id,
            'name'       => $candidate->name,
        ];
    }

    private function result(?array $product, bool $confident, string $reason, ?array $runnerUp = null, ?float $score = null): array
    {
        return [
            'product'   => $product,
            'confident' => $confident,
            'reason'    => $reason,
            'runner_up' => $runnerUp,
            'score'     => $score,
        ];
    }

    /** Lowercase, punctuation-stripped tokens, duplicates removed. */
    private function tokenize(string $value): array
    {
        $value = strtolower($value);
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '';

        return array_values(array_filter(explode(' ', trim($value))));
    }

    /**
     * Tokens reduced to the ones that actually carry identity: pure-numeric
     * tokens dropped (tracked separately by trailingNumber()), then
     * stopwords and decoration words excluded.
     */
    private function meaningfulTokens(string $value): array
    {
        $tokens = array_values(array_filter(
            $this->tokenize($value),
            fn ($token) => ! ctype_digit($token)
        ));

        return array_values(array_filter(
            $tokens,
            fn ($token) => ! in_array($token, self::STOPWORDS, true)
                && ! in_array($token, self::DECORATION_WORDS, true)
        ));
    }

    /**
     * Every EDITION_QUALIFIER_WORDS token $value states, as a set (order-
     * independent, no duplicates) -- empty when it states none. Two-word
     * idioms are folded to their canonical single token first (see
     * EDITION_QUALIFIER_PHRASES's own docblock).
     */
    private function editionQualifiers(string $value): array
    {
        $value = strtolower($value);

        foreach (self::EDITION_QUALIFIER_PHRASES as $phrase => $canonical) {
            $value = str_replace($phrase, ' '.$canonical.' ', $value);
        }

        $tokens = $this->tokenize($value);

        return array_values(array_unique(array_filter(
            $tokens,
            fn ($token) => in_array($token, self::EDITION_QUALIFIER_WORDS, true)
        )));
    }

    /** Whether two edition-qualifier sets are exactly equal (order-independent) -- both empty counts as equal. */
    private function editionQualifiersMatch(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }

    /** The last bare number $value states, or null if it states none. */
    private function trailingNumber(string $value): ?string
    {
        preg_match_all('/\b\d+\b/', $value, $matches);

        return $matches[0] ? end($matches[0]) : null;
    }

    /**
     * The intersection of two meaningful-token sets, with a shared token
     * that is itself wholly a substring of another shared token collapsed
     * away -- "war" riding along with the already-shared "warhammer" is not
     * a second, independent piece of identity evidence (the confirmed
     * Dawn of War / Total War collision shape).
     */
    private function sharedTokens(array $localTokens, array $remoteTokens): array
    {
        $shared = array_values(array_intersect($localTokens, $remoteTokens));

        return array_values(array_filter($shared, function ($token) use ($shared) {
            foreach ($shared as $other) {
                if ($other !== $token && str_contains($other, $token)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** Collapse a raw platform string to one of a handful of canonical keys, or '' if unrecognised/blank. */
    private function platformKey(string $platform): string
    {
        $key = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $platform) ?? '');

        if ($key === '') {
            return '';
        }

        foreach (self::PLATFORM_ALIASES as $canonical => $accepted) {
            if (in_array($key, $accepted, true)) {
                return $canonical;
            }
        }

        return '';
    }

    /** A raw region string, collapsed to uppercase/trimmed -- or '' for anything already treated as universal. */
    private function regionKey(string $region): string
    {
        $key = strtoupper(trim($region));

        return in_array($key, self::UNIVERSAL_REGIONS, true) ? '' : $key;
    }

    /** Either side stating no (or a universal) region satisfies any region; otherwise they must agree exactly. */
    private function regionsCompatible(string $a, string $b): bool
    {
        return $a === '' || $b === '' || $a === $b;
    }
}
