<?php

namespace App\Services\Suppliers\Exceptions;

use RuntimeException;

/**
 * Base for supplier failures that genuinely stop work.
 *
 * Ordinary API refusals should not throw — they come back as a failed
 * SupplierOrderResult or an empty catalog, so one unavailable supplier cannot halt
 * a sync across the others. These are for conditions the caller must handle.
 */
class SupplierException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $supplierKey = null,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }
}
