<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * No G2G category could be resolved for a product with enough confidence to trust.
 *
 * Raised instead of falling back to the first (or only) substring match, because a
 * category picked on a weak signal is exactly how a wallet top-up ended up listed
 * under "Game Top-Up" instead of "Gift Cards" — wrong but not obviously broken, so
 * nobody notices until a buyer does. Not listing a product costs a sale; listing it
 * under the wrong category costs a mismatched offer nobody can find or trust.
 */
class CategoryUnresolvedException extends RuntimeException
{
    public function __construct(
        public readonly ?string $rawCategory,
        public readonly ?string $bestCandidateName = null,
        public readonly float $bestScore = 0.0,
    ) {
        parent::__construct(sprintf(
            'Could not confidently resolve a G2G category for "%s"%s, and will not guess. Set it explicitly on the Match Reviews screen.',
            $rawCategory ?? '(none)',
            $bestCandidateName !== null
                ? sprintf(' (closest guess was "%s" at %.2f, below the confidence floor)', $bestCandidateName, $bestScore)
                : ''
        ));
    }
}
