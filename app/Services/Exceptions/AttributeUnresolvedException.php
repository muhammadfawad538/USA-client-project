<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * A required listing attribute could not be decided.
 *
 * Raised instead of picking one, because the alternative was
 * `$group['attribute_list'][0]` — the first attribute in the list, chosen
 * arbitrarily. That publishes a product against whatever denomination or region
 * happened to come first, which is the same defect as a bad product match one level
 * down, and it is invisible: the listing looks fine and sells the wrong thing.
 *
 * Not listing a product costs a sale. Listing it against the wrong attribute costs a
 * refund, a rating hit and the customer.
 */
class AttributeUnresolvedException extends RuntimeException
{
    public function __construct(
        public readonly string $groupName,
        public readonly ?string $lockedValue = null,
        public readonly array $available = [],
    ) {
        parent::__construct($lockedValue !== null
            ? sprintf(
                'The marketplace has no "%s" option matching the locked value "%s". Available: %s.',
                $groupName,
                $lockedValue,
                $available === [] ? 'none' : implode(', ', array_slice($available, 0, 8))
            )
            : sprintf(
                'Could not decide which "%s" option this product needs, and will not guess. '
                .'Set it explicitly on the Match Reviews screen.',
                $groupName
            ));
    }
}
