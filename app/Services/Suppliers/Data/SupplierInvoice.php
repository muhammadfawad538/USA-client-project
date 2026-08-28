<?php

namespace App\Services\Suppliers\Data;

use Carbon\CarbonInterface;

/**
 * An invoice as listed by a supplier.
 *
 * $downloadUrl is kept separate from the stored file: some suppliers issue
 * short-lived links, and the plan requires invoices to be downloaded into the
 * dashboard rather than linked to.
 */
class SupplierInvoice
{
    public function __construct(
        public readonly string $invoiceId,
        public readonly CarbonInterface $issuedAt,
        public readonly float $amount,
        /** Null when the supplier did not state one. Never guessed — a wrong currency misstates every figure derived from it. */
        public readonly ?string $currency,
        public readonly ?string $downloadUrl = null,
        public readonly ?string $orderReference = null,
        public readonly array $raw = [],
    ) {
    }

    public function toArray(): array
    {
        return [
            'invoice_id'      => $this->invoiceId,
            'issued_at'       => $this->issuedAt->toDateTimeString(),
            'amount'          => $this->amount,
            'currency'        => $this->currency,
            'download_url'    => $this->downloadUrl,
            'order_reference' => $this->orderReference,
        ];
    }
}
