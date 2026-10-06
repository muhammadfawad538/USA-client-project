<?php

namespace App\Services\Suppliers\Data;

/**
 * One product as offered by one supplier, in the shape the rest of the system
 * understands.
 *
 * Every connector converts its own API's response into this, so nothing
 * downstream — matching, routing, pricing — has to know which supplier a product
 * came from or how that supplier spells things.
 */
class SupplierProductData
{
    public function __construct(
        /** The supplier's own identifier. Unique within that supplier only. */
        public readonly string $supplierSku,
        public readonly string $name,
        /** Wholesale cost in $currency. */
        public readonly float $costPrice,
        /** Null when the supplier did not state one. Never guessed — a wrong currency misstates every figure derived from it. */
        public readonly ?string $currency,
        /** True, false, or a count when the supplier reports one. */
        public readonly bool $inStock = true,
        public readonly ?int $stockQuantity = null,
        /** Gift Card / Game Key / eSIM / Software / Mobile Top-Up. */
        public readonly ?string $productType = null,
        /** Canonical region code, or null when the supplier does not say. */
        public readonly ?string $region = null,
        public readonly ?string $platform = null,
        public readonly ?string $brand = null,
        public readonly ?float $faceValue = null,
        public readonly ?string $faceValueCurrency = null,
        /**
         * A card sold as a range rather than one fixed amount — "€25 to €89.99,
         * buyer's choice" — Reloadly's `RANGE` denomination type being the first
         * source of these. `faceValue` above still carries the floor (what a plain
         * fixed-value card would show), so a connector that never sets these three
         * behaves exactly as before; these only add the ceiling and the flag saying
         * there is one.
         */
        public readonly ?float $faceValueMin = null,
        public readonly ?float $faceValueMax = null,
        public readonly bool $isSelectableValue = false,
        /**
         * Media and copy for the storefront.
         *
         * Optional because the suppliers differ: Keybin sends covers, screenshots, a
         * trailer and system requirements; Zendit sends brand artwork and a
         * description on a separate endpoint; Relograde sends none at all. A product
         * without them still sells, it just shows as text.
         */
        public readonly ?string $imageUrl = null,
        /** @var array<int, string> further images, already deduplicated */
        public readonly array $gallery = [],
        public readonly ?string $videoUrl = null,
        public readonly ?string $description = null,
        public readonly ?string $requirements = null,
        public readonly ?string $restrictions = null,
        public readonly ?string $publisher = null,
        /**
         * When a title launches, and whether it has.
         *
         * Unreleased products used to be dropped at import. They are kept now, flagged
         * as pre-orders: the storefront sells them ahead of launch, the marketplaces
         * never see them because a buyer there expects a key immediately.
         */
        public readonly ?string $releaseDate = null,
        public readonly bool $isPreorder = false,
        /** The untouched supplier payload, kept for debugging and re-parsing. */
        public readonly array $raw = [],
    ) {
    }

    public function toArray(): array
    {
        return [
            'supplier_sku'        => $this->supplierSku,
            'name'                => $this->name,
            'cost_price'          => $this->costPrice,
            'currency'            => $this->currency,
            'in_stock'            => $this->inStock,
            'stock_quantity'      => $this->stockQuantity,
            'product_type'        => $this->productType,
            'region'              => $this->region,
            'platform'            => $this->platform,
            'brand'               => $this->brand,
            'face_value'          => $this->faceValue,
            'face_value_currency' => $this->faceValueCurrency,
            'image_url'           => $this->imageUrl,
            'gallery'             => $this->gallery,
            'video_url'           => $this->videoUrl,
            'description'         => $this->description,
        ];
    }
}
