<?php

namespace App\Services\Fulfilment;

use App\Models\Product;

/**
 * What PurchasePreflight::resolveMapping() needs from a marketplace-specific
 * mapping row, independent of which table it actually came from.
 *
 * G2G's own resolveMapping() returns a G2GProductMapping model directly,
 * which already has every one of these as a real attribute. G2A has no
 * equivalent mapping table -- it resolves via MarketplaceListing instead
 * (see PurchasePreflight::resolveG2AMapping()) -- so this is a plain value
 * object carrying the same three things denominationMismatch() and check()
 * actually read, letting both marketplaces share one preflight path without
 * either resolver pretending to be the other's model.
 */
final class PurchaseMapping
{
    public function __construct(
        public readonly ?Product $product,
        public readonly ?float $face_value_amount = null,
        public readonly ?string $face_value_currency = null,
    ) {}
}
